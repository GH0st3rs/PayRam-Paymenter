<?php

namespace Paymenter\Extensions\Gateways\PayRam;

use App\Attributes\ExtensionMeta;
use App\Classes\Extension\Gateway;
use App\Helpers\ExtensionHelper;
use App\Models\Invoice;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

#[ExtensionMeta(
    name: 'PayRam',
    description: 'Accept crypto payments (USDC, USDT, ETH and more) through your self-hosted PayRam.',
    version: '1.0.2',
    author: 'GH0st3rs',
    url: 'https://docs.payram.com',
)]
class PayRam extends Gateway
{
    /** Payment states in which the customer has paid the full requested amount. */
    private const PAID_STATES = ['FILLED', 'OVER_FILLED'];

    /** Payment states in which an existing PayRam payment can be shown to the customer again. */
    private const OPEN_STATES = ['OPEN', 'PARTIALLY_FILLED'];

    public function boot()
    {
        require __DIR__ . '/routes.php';
    }

    /**
     * Get all the configuration for the extension.
     *
     * @param array $values
     * @return array
     */
    public function getConfig($values = [])
    {
        return [
            [
                'name'        => 'base_url',
                'label'       => 'PayRam URL',
                'type'        => 'text',
                'description' => 'Your PayRam Site URL (PayRam > Settings > Site URL), for example https://payram.example.com. '
                    . 'Webhook URL to add in PayRam (Project > Webhook): ' . url('/extensions/gateways/payram/webhook'),
                'required'    => true,
            ],
            [
                'name'        => 'api_key',
                'label'       => 'Project API key',
                'type'        => 'text',
                'encrypted'   => true,
                'description' => 'API key of the PayRam project. It is also used to verify webhook signatures.',
                'required'    => true,
            ],
            [
                'name'        => 'currency',
                'label'       => 'Currency (optional)',
                'type'        => 'text',
                'description' => 'Limit payments to one currency, for example USDC. Leave empty to let the customer choose.',
            ],
            [
                'name'        => 'network',
                'label'       => 'Network (optional)',
                'type'        => 'text',
                'description' => 'Limit payments to one network, for example BASE. Use it together with the currency.',
            ],
        ];
    }

    /**
     * Return the PayRam payment page URL for the invoice.
     *
     * @param Invoice $invoice
     * @param float $total
     * @return string
     */
    public function pay(Invoice $invoice, $total)
    {
        // PayRam prices payments in USD only.
        if (strtoupper((string) $invoice->currency_code) !== 'USD') {
            Log::error('PayRam - Only USD invoices are supported', [
                'invoice_id' => $invoice->id,
                'currency'   => $invoice->currency_code,
            ]);
            throw new Exception('PayRam accepts USD invoices only.');
        }

        $amount = round((float) $total, 2);
        if ($amount <= 0) {
            throw new Exception('There is nothing to pay on this invoice.');
        }

        // Reuse the payment already created for this invoice, so repeated clicks
        // do not cancel it (PayRam cancels the open payment of the same customer
        // whenever a new one is created).
        $cacheKey = $this->cacheKey($invoice);
        $cached = Cache::get($cacheKey);
        if (!empty($cached['reference_id']) && !empty($cached['url'])) {
            $existing = $this->fetchPayment($cached['reference_id']);

            if ($existing['data'] !== null) {
                $state = $this->paymentState($existing['data']);

                if (in_array($state, self::PAID_STATES, true)) {
                    // The webhook may have been missed: settle the invoice now.
                    $this->settleFromPayment($cached['reference_id'], $existing['data']);

                    return route('invoices.show', $invoice);
                }

                $requested = (float) ($this->pick($existing['data'], ['amountInUSD', 'amount_in_usd']) ?? 0);
                if ($state === 'PARTIALLY_FILLED' || ($state === 'OPEN' && abs($requested - $amount) < 0.005)) {
                    return $cached['url'];
                }
            }
        }

        $body = [
            'customerEmail' => $invoice->user->email,
            'customerID'    => $this->customerId($invoice),
            'amountInUSD'   => $amount,
            'invoiceID'     => (string) $invoice->id,
        ];
        if ($currency = trim((string) $this->config('currency'))) {
            $body['currency'] = strtoupper($currency);
        }
        if ($network = trim((string) $this->config('network'))) {
            $body['network'] = strtoupper($network);
        }

        try {
            $response = Http::withHeaders($this->headers())
                ->timeout(15)
                ->post($this->baseUrl() . '/api/v1/payment', $body);
        } catch (\Throwable $e) {
            Log::error('PayRam - Payment creation request failed', [
                'invoice_id' => $invoice->id,
                'error'      => $e->getMessage(),
            ]);
            throw new Exception('Unable to start the crypto payment. Please try again later.');
        }

        $reference = $response->json('reference_id');
        if (!$response->successful() || !is_string($reference) || $reference === '') {
            Log::error('PayRam - Payment creation failed', [
                'invoice_id' => $invoice->id,
                'status'     => $response->status(),
                'response'   => $response->body(),
            ]);
            throw new Exception('Unable to start the crypto payment. Please try again later.');
        }

        $url = $response->json('url');
        if (!is_string($url) || $url === '') {
            $url = $this->baseUrl() . '/payments?reference_id=' . rawurlencode($reference) . '&host=' . rawurlencode($this->baseUrl());
        }

        // The payment page is built by PayRam from its own Site URL. If that is not
        // the URL entered here, customers would land on a wrong address.
        if (parse_url($url, PHP_URL_HOST) !== parse_url($this->baseUrl(), PHP_URL_HOST)) {
            Log::warning('PayRam - Payment URL host differs from the configured PayRam URL. Check PayRam > Settings > Site URL.', [
                'payment_url' => $url,
                'base_url'    => $this->baseUrl(),
            ]);
        }

        Cache::put($cacheKey, [
            'reference_id' => $reference,
            'url'          => $url,
        ], now()->addDays(30));

        Log::info('PayRam - Payment created', [
            'invoice_id'   => $invoice->id,
            'reference_id' => $reference,
            'amount'       => $amount,
            'customer_id'  => $body['customerID'],
            'currency'     => $body['currency'] ?? null,
            'network'      => $body['network'] ?? null,
            'url'          => $url,
        ]);

        return $url;
    }

    public function webhook(Request $request)
    {
        $rawBody = $request->getContent();

        $signature = (string) $request->header('X-Payram-Signature');
        $validSignature = $this->validSignature($rawBody, $signature);
        $payload = json_decode($rawBody, true);

        if (!$validSignature) {
            Log::warning('PayRam - Webhook signature check failed', [
                'ip'                => $request->ip(),
                'signature_present' => $signature !== '',
            ]);

            return response()->json(['success' => false, 'message' => 'Invalid signature'], 401);
        }

        $reference = is_array($payload) ? ($payload['reference_id'] ?? null) : null;
        if (!is_string($reference) || $reference === '') {
            return response()->json(['success' => false, 'message' => 'Missing reference_id'], 400);
        }

        $status = strtoupper((string) ($payload['status'] ?? ''));
        if (!in_array($status, self::PAID_STATES, true)) {
            Log::info('PayRam - Webhook ignored, payment not fully paid', [
                'reference_id' => $reference,
                'status'       => $status,
            ]);

            return response()->json(['status' => 'ignored']);
        }

        // Do not trust the webhook body for amounts: ask PayRam for the payment.
        $result = $this->settle($reference);
        if ($result === 'retry') {
            // Any 4xx/5xx makes PayRam retry the delivery later.
            return response()->json(['success' => false, 'message' => 'Unable to verify the payment right now'], 503);
        }

        return response()->json(['status' => $result]);
    }

    /**
     * Fetch the payment from PayRam and credit the invoice when it is fully paid.
     *
     * @return string paid|ignored|retry
     */
    private function settle(string $reference): string
    {
        $result = $this->fetchPayment($reference);

        if ($result['data'] === null) {
            if ($result['status'] === 404) {
                Log::warning('PayRam - Payment not found', ['reference_id' => $reference]);

                return 'ignored';
            }

            return 'retry';
        }

        return $this->settleFromPayment($reference, $result['data']);
    }

    /**
     * @return string paid|ignored
     */
    private function settleFromPayment(string $reference, array $payment): string
    {
        $state = $this->paymentState($payment);
        if (!in_array($state, self::PAID_STATES, true)) {
            return 'ignored';
        }

        $returnedReference = $this->pick($payment, ['referenceID', 'reference_id']);
        if ($returnedReference !== null && (string) $returnedReference !== $reference) {
            Log::warning('PayRam - Payment reference mismatch', [
                'expected' => $reference,
                'actual'   => $returnedReference,
            ]);

            return 'ignored';
        }

        $invoiceId = $this->pick($payment, ['invoiceID', 'invoice_id', 'invoiceId']);
        if (!is_scalar($invoiceId) || !ctype_digit((string) $invoiceId)) {
            Log::warning('PayRam - Payment has no Paymenter invoice id', [
                'reference_id' => $reference,
                'invoice_id'   => $invoiceId,
            ]);

            return 'ignored';
        }

        $invoice = Invoice::find((int) $invoiceId);
        if (!$invoice) {
            Log::warning('PayRam - Invoice not found', [
                'reference_id' => $reference,
                'invoice_id'   => $invoiceId,
            ]);

            return 'ignored';
        }

        // The payment must belong to the customer of this invoice (protects against
        // another application using the same PayRam project with colliding invoice ids).
        $customerId = $this->pick($payment, ['customerID', 'customer_id', 'customerId']);
        if ($customerId !== null && (string) $customerId !== $this->customerId($invoice)) {
            Log::warning('PayRam - Payment customer does not match the invoice owner', [
                'reference_id' => $reference,
                'invoice_id'   => $invoice->id,
                'customer_id'  => $customerId,
            ]);

            return 'ignored';
        }

        if (strtoupper((string) $invoice->currency_code) !== 'USD') {
            Log::warning('PayRam - Invoice is not in USD', [
                'reference_id' => $reference,
                'invoice_id'   => $invoice->id,
                'currency'     => $invoice->currency_code,
            ]);

            return 'ignored';
        }

        $amount = round((float) ($this->pick($payment, ['amountInUSD', 'amount_in_usd']) ?? 0), 2);
        if ($amount <= 0) {
            Log::warning('PayRam - Payment has no USD amount', ['reference_id' => $reference]);

            return 'ignored';
        }

        if (abs((float) $invoice->remaining - $amount) > 0.01) {
            Log::warning('PayRam - Paid amount differs from the amount left on the invoice', [
                'reference_id' => $reference,
                'invoice_id'   => $invoice->id,
                'paid'         => $amount,
                'remaining'    => (float) $invoice->remaining,
            ]);
        }
        if ($state === 'OVER_FILLED') {
            Log::warning('PayRam - Customer paid more than requested, handle the difference manually', [
                'reference_id' => $reference,
                'invoice_id'   => $invoice->id,
            ]);
        }

        // The PayRam reference is the transaction id, so a repeated delivery
        // updates the same transaction instead of adding a second payment.
        ExtensionHelper::addPayment($invoice->id, 'PayRam', $amount, 0, $reference);

        Log::info('PayRam - Invoice credited', [
            'invoice_id'   => $invoice->id,
            'reference_id' => $reference,
            'amount'       => $amount,
            'state'        => $state,
        ]);

        return 'paid';
    }

    /**
     * @return array{status:int, data:?array}
     */
    private function fetchPayment(string $reference): array
    {
        $url = $this->baseUrl() . '/api/v1/payment/reference/' . rawurlencode($reference);

        try {
            $response = Http::withHeaders($this->headers())->timeout(15)->get($url);
        } catch (\Throwable $e) {
            Log::error('PayRam - Payment status request failed', [
                'reference_id' => $reference,
                'error'        => $e->getMessage(),
            ]);

            return ['status' => 0, 'data' => null];
        }

        if (!$response->successful()) {
            Log::warning('PayRam - Payment status request returned an error', [
                'reference_id' => $reference,
                'status'       => $response->status(),
                'response'     => $response->body(),
            ]);

            return ['status' => $response->status(), 'data' => null];
        }

        $data = $response->json();

        if (is_array($data) && isset($data['data']) && is_array($data['data'])) {
            $data = $data['data'];
        }

        return ['status' => $response->status(), 'data' => is_array($data) ? $data : null];
    }

    private function validSignature(string $rawBody, string $header): bool
    {
        $key = trim((string) $this->config('api_key'));
        $header = strtolower(trim($header));
        if ($key === '' || $header === '') {
            return false;
        }

        $expected = 'sha256=' . hash_hmac('sha256', $rawBody, $key);

        return hash_equals($expected, $header);
    }

    private function paymentState(array $payment): string
    {
        return strtoupper((string) ($this->pick($payment, ['paymentState', 'payment_state', 'status']) ?? ''));
    }

    private function pick(array $data, array $keys)
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $data) && $data[$key] !== null) {
                return $data[$key];
            }
        }

        return null;
    }

    private function customerId(Invoice $invoice): string
    {
        return 'paymenter-user-' . $invoice->user_id;
    }

    private function cacheKey(Invoice $invoice): string
    {
        return 'payram_payment_' . $invoice->id;
    }

    private function headers(): array
    {
        return [
            'API-Key'      => trim((string) $this->config('api_key')),
            'Content-Type' => 'application/json',
            'Accept'       => 'application/json',
        ];
    }

    private function baseUrl(): string
    {
        return rtrim(trim((string) $this->config('base_url')), '/');
    }
}
