<?php

namespace JBD\PaymentGateways\Tests;

use JBD\PaymentGateways\Exceptions\GatewayException;
use JBD\PaymentGateways\Exceptions\InvalidCredentialsException;
use JBD\PaymentGateways\Item;
use JBD\PaymentGateways\Payment;
use JBD\PaymentGateways\PaymentGateway;
use JBD\PaymentGateways\Provider;
use JBD\PaymentGateways\Status;
use JBD\PaymentGateways\WebhookEvent;
use Mollie\Api\Fake\MockMollieClient;
use Mollie\Api\Fake\MockResponse;
use Mollie\Api\Fake\SequenceMockResponse;
use Mollie\Api\Http\PendingRequest;
use Mollie\Api\Http\Requests\CancelPaymentRequest;
use Mollie\Api\Http\Requests\CreatePaymentCaptureRequest;
use Mollie\Api\Http\Requests\CreatePaymentRefundRequest;
use Mollie\Api\Http\Requests\CreatePaymentRequest;
use Mollie\Api\Http\Requests\GetPaymentRequest;
use Mollie\Api\Http\Requests\ReleasePaymentAuthorizationRequest;
use Mollie\Api\MollieApiClient;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

/**
 * What Mollie can't produce without a buyer in the browser: everything after the payment was created. The SDK's fake
 * client answers, the provider and the SDK's parsing are real.
 */
class MollieOfflineTest extends TestCase {
	private const string TIME = '2026-01-02T03:04:05+00:00';

	private function payment(float $amount = 10.0, string $currency = 'EUR'): Payment {
		$payment = new Payment();
		$payment->setProviderId('tr_1');
		$payment->setAmount($amount);
		$payment->setCurrencyCode($currency);
		$payment->setDescription('Test');
		return $payment;
	}

	private function response(string $status, array $fields = [], array $embedded = []): MockResponse {
		return MockResponse::ok($fields + ['resource' => 'payment', 'id' => 'tr_1', 'description' => 'Test', 'status' => $status,
			'amount' => self::eur('10.00'), 'createdAt' => self::TIME] + (empty($embedded) ? [] : ['_embedded' => $embedded]));
	}

	private static function eur(string $value): array {
		return ['currency' => 'EUR', 'value' => $value];
	}

	private static function refundOf(string $value, string $status = 'refunded'): array {
		return ['resource' => 'refund', 'id' => 're_1', 'status' => $status, 'createdAt' => self::TIME, 'amount' => self::eur($value)];
	}

	private static function chargeback(string $id, ?string $reversedAt = null, string $value = '10.00'): array {
		return ['resource' => 'chargeback', 'id' => $id, 'createdAt' => self::TIME, 'reversedAt' => $reversedAt, 'amount' => self::eur($value)];
	}

	private function webhook(string $body): RequestInterface {
		$factory = new Psr17Factory();
		return $factory->createRequest('POST', 'https://example.com/webhook')->withBody($factory->createStream($body));
	}

	/**
	 * The JSON payload of the only request of this class.
	 */
	private function payload(MockMollieClient $client, string $class): array {
		$payload = null;
		$client->assertSent(function (PendingRequest $request) use ($class, &$payload) {
			if ($request->getRequest() instanceof $class) {
				$payload = json_decode((string)$request->createPsrRequest()->getBody(), true);
				return true;
			}
			return false;
		});
		return $payload;
	}

	/**
	 * Creates payments with items, in a currency without minor unit, and with different methods.
	 * Why: Wrong amounts are rejected or charge the wrong sum. Only methods that can be captured later may be authorized
	 * first.
	 */
	public function testCreatingSendsAmountsLinesAndCaptureMode(): void {
		$create = function (Payment $payment, array $options = []): array {
			$client = MollieApiClient::fake([CreatePaymentRequest::class => $this->response('open', ['_links' => ['checkout' => ['href' => 'https://www.mollie.com/checkout/1', 'type' => 'text/html']]])]);
			$provider = new FakeMollie($client);
			$provider->setOptions($options);
			$this->assertSame('https://www.mollie.com/checkout/1', $provider->create($payment));
			return $this->payload($client, CreatePaymentRequest::class);
		};
		$payment = $this->payment(59.97);
		$payment->setProviderId(null);
		$payment->getCustomer()->setEmail('john@doe.com');
		$payment->setItems([new Item('Shirt', 19.99, 3)]);

		$payload = $create($payment, ['payment_method_types' => ['creditcard'], 'webhook_url' => 'https://example.com/webhook']);

		$this->assertSame('tr_1', $payment->getProviderId());
		$this->assertEquals(self::eur('59.97'), $payload['amount']);
		$this->assertEquals(self::eur('19.99'), $payload['lines'][0]['unitPrice']);
		$this->assertEquals(self::eur('59.97'), $payload['lines'][0]['totalAmount']);
		$this->assertSame(['email' => 'john@doe.com'], $payload['billingAddress']);
		$this->assertSame('https://example.com/webhook', $payload['webhookUrl']);
		$this->assertSame('manual', $payload['captureMode']);

		$this->assertArrayNotHasKey('captureMode', $create($this->payment(), ['payment_method_types' => ['creditcard', 'ideal']]));
		$this->assertArrayNotHasKey('captureMode', $create($this->payment()));
		$this->assertSame('1000', $create($this->payment(1000, 'JPY'))['amount']['value']);
		$this->assertSame('1000', $create($this->payment(1000, 'ISK'))['amount']['value']);
	}

	/**
	 * Reads payments without money movement.
	 * Why: A caller settles or gives up a payment by this status and dates it by the time of the provider.
	 */
	#[DataProvider('statusesWithoutMoney')]
	public function testAStatusWithoutMoneyIsMapped(string $mollie, array $fields, Status $expected, bool $dated = true, ?string $reason = null): void {
		$provider = new FakeMollie(MollieApiClient::fake([GetPaymentRequest::class => $this->response($mollie, $fields)]));

		$event = $provider->fetchStatus($this->payment());

		$this->assertSame($expected, $event->status);
		$this->assertSame($dated ? strtotime(self::TIME) : null, $event->occurredAt);
		$this->assertSame($reason, $event->failureReason);
	}

	public static function statusesWithoutMoney(): array {
		return [
			'open' => ['open', [], Status::Open, false],
			'pending' => ['pending', [], Status::Pending],
			'authorized' => ['authorized', ['authorizedAt' => self::TIME], Status::Authorized],
			'canceled' => ['canceled', ['canceledAt' => self::TIME], Status::Cancelled],
			'expired' => ['expired', ['expiredAt' => self::TIME], Status::Cancelled],
			'declined' => ['failed', ['failedAt' => self::TIME, 'details' => ['failureReason' => 'insufficient_funds']], Status::Failed, true, WebhookEvent::REASON_DECLINED],
			'blocked' => ['failed', ['failedAt' => self::TIME, 'details' => ['failureReason' => 'possible_fraud']], Status::Failed, true, WebhookEvent::REASON_BLOCKED],
			'unknown to the SDK' => ['something_new', [], Status::Pending],
		];
	}

	/**
	 * Executes an authorized payment, once with the capture still in progress afterwards, and one already being captured.
	 * Why: The money must be taken once, and must not count as received before Mollie confirms it.
	 */
	public function testExecutingCapturesAnAuthorizedPaymentOnce(): void {
		$capture = ['resource' => 'capture', 'id' => 'cpt_1', 'status' => 'pending', 'createdAt' => self::TIME, 'amount' => self::eur('10.00')];
		$run = function (MockResponse ...$responses) use ($capture): array {
			$client = MollieApiClient::fake([
				GetPaymentRequest::class => new SequenceMockResponse(...$responses),
				CreatePaymentCaptureRequest::class => MockResponse::created($capture),
			]);
			return [(new FakeMollie($client))->execute($this->payment()), $client];
		};

		[$paid, $client] = $run($this->response('authorized'), $this->response('paid', ['paidAt' => self::TIME], ['captures' => [$capture]]));
		$this->assertSame(Status::Succeeded, $paid);
		$client->assertSent(CreatePaymentCaptureRequest::class);

		[$pending] = $run($this->response('authorized'), $this->response('authorized', [], ['captures' => [$capture]]));
		$this->assertSame(Status::Pending, $pending);

		[$again, $client] = $run($this->response('authorized', [], ['captures' => [$capture]]));
		$this->assertSame(Status::Pending, $again);
		$client->assertSentCount(1);
	}

	/**
	 * Reads paid payments with refunds and chargebacks.
	 * Why: Mollie leaves them `paid`, a caller would keep money in the ledger that is gone.
	 */
	#[DataProvider('paidPayments')]
	public function testRefundsAndChargebacksDecideAPaidPayment(array $embedded, Status $status, ?float $refunded = null, ?float $disputed = null, bool $won = false, ?string $disputeId = null): void {
		$provider = new FakeMollie(MollieApiClient::fake([GetPaymentRequest::class => $this->response('paid', ['paidAt' => self::TIME], $embedded)]));

		$event = $provider->fetchStatus($this->payment());

		$this->assertSame([$status, $refunded, $disputed, $won, $disputeId], [$event->status, $event->refundedTotal, $event->disputedAmount, $event->disputeWon, $event->disputeId]);
		$this->assertNull($event->occurredAt);
	}

	public static function paidPayments(): array {
		$reversed = self::chargeback('chb_1', '2026-02-02T00:00:00+00:00');
		return [
			'paid' => [[], Status::Succeeded],
			'partly refunded' => [['refunds' => [self::refundOf('0.10'), self::refundOf('0.20', 'queued')]], Status::PartiallyRefunded, 0.3],
			'refunded' => [['refunds' => [self::refundOf('4.00'), self::refundOf('6.00', 'pending')]], Status::Refunded, 10.0],
			'refund failed' => [['refunds' => [self::refundOf('10.00', 'failed'), self::refundOf('1.00', 'canceled')]], Status::Succeeded, 0.0],
			'charged back' => [['chargebacks' => [self::chargeback('chb_1')]], Status::Disputed, null, 10.0, false, 'chb_1'],
			'reversed' => [['chargebacks' => [$reversed]], Status::Succeeded, null, 10.0, true, 'chb_1'],
			'charged back again' => [['chargebacks' => [$reversed, self::chargeback('chb_2')]], Status::Disputed, null, 10.0, false, 'chb_2'],
			'reversed after refund' => [['refunds' => [self::refundOf('1.00')], 'chargebacks' => [$reversed]], Status::PartiallyRefunded, 1.0, 10.0, true, 'chb_1'],
		];
	}

	/**
	 * Refunds the rest after a partial refund, a part, and a payment that is refunded already.
	 * Why: Without amount the full amount would be rejected (or refunded twice) after a partial refund.
	 */
	public function testRefundingWithoutAmountRefundsTheRest(): void {
		$refund = function (?float $amount, array $refunds): array {
			$client = MollieApiClient::fake([
				GetPaymentRequest::class => $this->response('paid', [], ['refunds' => $refunds]),
				CreatePaymentRefundRequest::class => MockResponse::created(self::refundOf('1.00', 'pending') + ['paymentId' => 'tr_1']),
			]);
			$payment = $this->payment();
			(new FakeMollie($client))->refund($payment, $amount);
			return [$payment->getStatus(), $this->payload($client, CreatePaymentRefundRequest::class)['amount']['value']];
		};

		$this->assertSame([Status::Refunded, '7.50'], $refund(null, [self::refundOf('2.50')]));
		$this->assertSame([Status::PartiallyRefunded, '2.50'], $refund(2.5, []));
		$this->assertSame([Status::Refunded, '7.50'], $refund(7.5, [self::refundOf('2.50')]));
		$this->expectException(GatewayException::class);
		$refund(null, [self::refundOf('10.00')]);
	}

	/**
	 * Cancels an open, an authorized and a paid payment, and an open one Mollie doesn't allow to cancel.
	 * Why: A payment stored as Cancelled must not be payable any more.
	 */
	public function testCancelling(): void {
		$cancel = function (MockResponse $response, array $expected = []): Payment {
			$client = MollieApiClient::fake([GetPaymentRequest::class => $response] + $expected);
			$payment = $this->payment();
			(new FakeMollie($client))->cancel($payment);
			$client->assertSentCount(1 + count($expected));
			return $payment;
		};

		$this->assertSame(Status::Cancelled, $cancel($this->response('open', ['isCancelable' => true]), [CancelPaymentRequest::class => $this->response('canceled')])->getStatus());
		$this->assertSame(Status::Cancelled, $cancel($this->response('authorized'), [ReleasePaymentAuthorizationRequest::class => new MockResponse('', 202)])->getStatus());
		$this->assertSame(Status::Cancelled, $cancel($this->response('expired'))->getStatus());
		foreach ([$this->response('paid'), $this->response('open', ['isCancelable' => false])] as $response) {
			try {
				$cancel($response);
				$this->fail('The payment can not be cancelled');
			} catch (GatewayException $e) {
				$this->assertStringContainsString('cannot be cancelled', $e->getMessage());
			}
		}
	}

	/**
	 * Parses the webhook of an authorized and of a paid payment, of another payment, and malformed ones.
	 * Why: The webhook is unsigned, so only the payment's id is taken from it and the state comes from the API.
	 */
	public function testAWebhookOnlyNamesThePayment(): void {
		$provider = new FakeMollie(MollieApiClient::fake([GetPaymentRequest::class => new SequenceMockResponse(
			$this->response('authorized', ['authorizedAt' => self::TIME]),
			$this->response('paid', ['paidAt' => self::TIME]),
		)]));
		$request = $this->webhook('id=tr_1');

		$this->assertSame(['tr_1'], $provider->getProviderIdsFromWebhook($request));
		foreach (['', 'id=', 'id[]=tr_1', 'id=tr_1/refunds', 'id=ord_1', '{"id":"tr_1"}'] as $body) {
			$this->assertSame([], $provider->getProviderIdsFromWebhook($this->webhook($body)));
		}
		$authorized = $provider->parseWebhook($this->payment(), $request);
		$this->assertSame([Status::Authorized, true], [$authorized->status, $authorized->checkoutCompleted]);
		$paid = $provider->parseWebhook($this->payment(), $request);
		$this->assertSame([Status::Succeeded, false, strtotime(self::TIME)], [$paid->status, $paid->checkoutCompleted, $paid->occurredAt]);

		$this->expectException(GatewayException::class);
		$provider->parseWebhook($this->payment(), $this->webhook('id=tr_2'));
	}

	/**
	 * Lets Mollie reject a request, and uses a malformed API key.
	 * Why: Callers only catch the library's exceptions, and show the reason to staff.
	 */
	public function testErrorsAreGatewayExceptions(): void {
		$provider = new FakeMollie(MollieApiClient::fake([GetPaymentRequest::class => MockResponse::notFound('No payment exists')]));
		try {
			$provider->fetchStatus($this->payment());
			$this->fail('An unknown payment must fail');
		} catch (GatewayException $e) {
			$this->assertStringEndsWith('No payment exists', $e->getMessage());
		}

		$this->expectException(GatewayException::class);
		(new PaymentGateway(Provider::Mollie, ['api_key' => 'invalid']))->fetchStatus($this->payment());
	}

	/**
	 * Makes a gateway without API key.
	 * Why: The mistake must show when the gateway is configured, not when a buyer pays.
	 */
	public function testTheApiKeyIsRequired(): void {
		$this->expectException(InvalidCredentialsException::class);

		new PaymentGateway(Provider::Mollie);
	}
}
