<?php

namespace JBD\PaymentGateways\Tests;

use JBD\PaymentGateways\Exceptions\InvalidOptionsException;
use JBD\PaymentGateways\Item;
use JBD\PaymentGateways\Payment;
use JBD\PaymentGateways\PaymentGateway;
use JBD\PaymentGateways\Provider;
use JBD\PaymentGateways\Status;
use JBD\PaymentGateways\WebhookEvent;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

/**
 * What Stripe can't produce without a buyer: a completed Checkout session needs somebody on the Checkout page, a closed
 * dispute needs the dispute process. Everything else is tested against the test API in {@see StripeTest}. The event is built and signed here and verified by the real
 * gateway, no request goes to Stripe.
 */
class StripeOfflineTest extends TestCase {
	private const string SECRET = 'whsec_test';

	/**
	 * Parses a `checkout.session.completed` and reads its ids.
	 * Why: The event does not mean paid, authorized payments still have to be captured by `execute()`. A payment is stored
	 * with its session id until then, so the session must be named first.
	 */
	public function testACompletedCheckoutIsToBeSettled(): void {
		$gateway = new PaymentGateway(Provider::Stripe_Checkout, ['secret_key' => 'sk_test', 'webhook_secret' => self::SECRET]);
		$payment = new Payment();
		$payment->setProviderId('cs_1');
		$payment->setCurrencyCode('EUR');
		$payment->setStatus(Status::Open);
		$body = json_encode(['id' => 'evt_1', 'object' => 'event', 'type' => 'checkout.session.completed', 'data' => ['object' => ['id' => 'cs_1', 'object' => 'checkout.session', 'payment_intent' => 'pi_123']]]);
		$time = time();
		$factory = new Psr17Factory();
		$request = $factory->createRequest('POST', 'https://example.com/webhook')
			->withHeader('Stripe-Signature', "t=$time,v1=" . hash_hmac('sha256', "$time.$body", self::SECRET))
			->withBody($factory->createStream($body));

		$event = $gateway->parseWebhook($payment, $request);

		$this->assertTrue($event->checkoutCompleted);
		$this->assertSame(Status::Open, $event->status);
		$this->assertSame(['cs_1', 'pi_123'], $gateway->getProviderIdsFromWebhook($request));
	}

	/**
	 * Parses `charge.dispute.closed` once won and once lost, and a repeated `payment_intent.succeeded`, for a disputed
	 * payment.
	 * Why: Only the won closing may end the chargeback in the caller's ledger, so only it carries `disputeWon`. A
	 * Succeeded without it is no decision about the dispute.
	 */
	public function testOnlyAWonDisputeIsReportedAsWon(): void {
		$gateway = new PaymentGateway(Provider::Stripe_Checkout, ['secret_key' => 'sk_test', 'webhook_secret' => self::SECRET]);
		$payment = new Payment();
		$payment->setProviderId('pi_123');
		$payment->setCurrencyCode('EUR');
		$payment->setStatus(Status::Disputed);
		$dispute = fn(string $status) => ['id' => 'dp_1', 'object' => 'dispute', 'payment_intent' => 'pi_123', 'status' => $status];

		$won = $gateway->parseWebhook($payment, $this->event('charge.dispute.closed', $dispute('won')));
		$lost = $gateway->parseWebhook($payment, $this->event('charge.dispute.closed', $dispute('lost')));
		$repeated = $gateway->parseWebhook($payment, $this->event('payment_intent.succeeded', ['id' => 'pi_123', 'object' => 'payment_intent', 'status' => 'succeeded']));

		$this->assertSame([Status::Succeeded, true], [$won->status, $won->disputeWon]);
		$this->assertSame([Status::Disputed, false], [$lost->status, $lost->disputeWon]);
		$this->assertSame([Status::Disputed, false], [$repeated->status, $repeated->disputeWon]);
	}

	/**
	 * Parses the events of an inquiry: opened (`warning_needs_response`), escalated to a chargeback (`updated` to
	 * `needs_response`), and an inquiry that closed without chargeback (`warning_closed`).
	 * Why: An inquiry withdraws no funds. Reported as Disputed, the caller's ledger would show the money as gone for up
	 * to 120 days although it never left. Its escalation comes as an update of the same dispute, not as a new one.
	 */
	public function testAnInquiryIsNoChargebackUntilItIsEscalated(): void {
		$gateway = new PaymentGateway(Provider::Stripe_Checkout, ['secret_key' => 'sk_test', 'webhook_secret' => self::SECRET]);
		$payment = new Payment();
		$payment->setProviderId('pi_123');
		$payment->setCurrencyCode('EUR');
		$payment->setStatus(Status::Succeeded);
		$dispute = fn(string $status) => ['id' => 'dp_1', 'object' => 'dispute', 'payment_intent' => 'pi_123', 'amount' => 1000, 'currency' => 'eur', 'status' => $status];

		$inquiry = $gateway->parseWebhook($payment, $this->event('charge.dispute.created', $dispute('warning_needs_response')));
		$escalated = $gateway->parseWebhook($payment, $this->event('charge.dispute.updated', $dispute('needs_response')));
		$closed = $gateway->parseWebhook($payment, $this->event('charge.dispute.closed', $dispute('warning_closed')));

		$this->assertSame([Status::Succeeded, null, 'dp_1'], [$inquiry->status, $inquiry->disputedAmount, $inquiry->disputeId]);
		$this->assertSame([Status::Disputed, 10.0, 'dp_1'], [$escalated->status, $escalated->disputedAmount, $escalated->disputeId]);
		$this->assertSame([Status::Succeeded, true, null], [$closed->status, $closed->disputeWon, $closed->disputedAmount]);
	}

	/**
	 * Parses a won and a lost `charge.dispute.closed` with their amount.
	 * Why: Events arrive in any order. Without the amount a caller could not book a dispute whose opening arrived late
	 * or never: a lost one would leave the money in the ledger, a won one could not be told from an inquiry.
	 */
	public function testAClosedDisputeCarriesItsIdAndAmount(): void {
		$gateway = new PaymentGateway(Provider::Stripe_Checkout, ['secret_key' => 'sk_test', 'webhook_secret' => self::SECRET]);
		$payment = new Payment();
		$payment->setProviderId('pi_123');
		$payment->setCurrencyCode('EUR');
		$payment->setStatus(Status::Succeeded);
		$dispute = fn(string $status) => ['id' => 'dp_1', 'object' => 'dispute', 'payment_intent' => 'pi_123', 'amount' => 500, 'currency' => 'eur', 'status' => $status];

		$won = $gateway->parseWebhook($payment, $this->event('charge.dispute.closed', $dispute('won')));
		$lost = $gateway->parseWebhook($payment, $this->event('charge.dispute.closed', $dispute('lost')));

		$this->assertSame([Status::Succeeded, true, 5.0, 'dp_1'], [$won->status, $won->disputeWon, $won->disputedAmount, $won->disputeId]);
		$this->assertSame([Status::Disputed, false, 5.0, 'dp_1'], [$lost->status, $lost->disputeWon, $lost->disputedAmount, $lost->disputeId]);
	}

	/**
	 * A succeeded payment intent with its charge.
	 */
	private function paymentIntent(array $charge = [], string $status = 'succeeded'): array {
		return ['id' => 'pi_123', 'object' => 'payment_intent', 'status' => $status, 'amount' => 10000, 'currency' => 'eur',
			'latest_charge' => $charge + ['id' => 'ch_1', 'object' => 'charge', 'currency' => 'eur', 'amount' => 10000, 'amount_refunded' => 0, 'refunded' => false, 'dispute' => null]];
	}

	private function storedPayment(Status $status = Status::Pending): Payment {
		$payment = new Payment();
		$payment->setProviderId('pi_123');
		$payment->setCurrencyCode('EUR');
		$payment->setAmount(100.0);
		$payment->setStatus($status);
		return $payment;
	}

	/**
	 * Fetches the state of payments whose payment intent is `succeeded`: untouched, refunded completely, refunded in part.
	 * Why: Stripe leaves the payment intent `succeeded` after a refund. Read from the payment intent alone, refunded
	 * payments that were never booked were booked as income without their refunds.
	 */
	public function testFetchingAPaymentReportsItsRefunds(): void {
		$untouched = (new FakeStripe(['pi_123' => $this->paymentIntent()]))->fetchStatus($this->storedPayment());
		$refunded = (new FakeStripe(['pi_123' => $this->paymentIntent(['amount_refunded' => 10000, 'refunded' => true])]))->fetchStatus($this->storedPayment());
		$partially = (new FakeStripe(['pi_123' => $this->paymentIntent(['amount_refunded' => 6000])]))->fetchStatus($this->storedPayment());

		$this->assertSame([Status::Succeeded, null], [$untouched->status, $untouched->refundedTotal]);
		$this->assertSame([Status::Refunded, 100.0], [$refunded->status, $refunded->refundedTotal]);
		$this->assertSame([Status::PartiallyRefunded, 60.0], [$partially->status, $partially->refundedTotal]);
	}

	/**
	 * Fetches a payment that is still processing (SEPA) and settles one that was refunded meanwhile with `execute()`.
	 * Why: Pending payments are checked without webhooks; a processing payment must stay pending. `execute()` settles
	 * old Checkout sessions and must not report a refunded payment as succeeded either.
	 */
	public function testAProcessingPaymentStaysPendingAndExecuteSeesRefunds(): void {
		$processing = (new FakeStripe(['pi_123' => $this->paymentIntent(status: 'processing')]))->fetchStatus($this->storedPayment());
		$payment = $this->storedPayment(Status::Open);
		$executed = (new FakeStripe(['pi_123' => $this->paymentIntent(['amount_refunded' => 10000, 'refunded' => true])]))->execute($payment);

		$this->assertSame(Status::Pending, $processing->status);
		$this->assertSame([Status::Refunded, Status::Refunded], [$executed, $payment->getStatus()]);
	}

	/**
	 * Asks for an open session whose payment intent waits for the customer (Klarna aborted, card declined), with
	 * `fetchStatus()` and `execute()`.
	 * Why: Only the payment intent counted, so a payment the customer never completed was Pending like a debit on its way.
	 * The caller waited a day for money that never came, and lost the session id it needs to expire the session.
	 */
	#[TestWith(['requires_action'])]
	#[TestWith(['requires_payment_method'])]
	public function testAnOpenSessionStaysOpenWithAPaymentIntent(string $status): void {
		$stripe = new FakeStripe(['pi_123' => $this->paymentIntent(status: $status)], ['cs_1' => ['id' => 'cs_1', 'object' => 'checkout.session', 'status' => 'open', 'payment_intent' => 'pi_123']]);
		$payment = $this->storedPayment(Status::Open);
		$payment->setProviderId('cs_1');

		$this->assertSame(Status::Open, $stripe->fetchStatus($payment)->status);
		$this->assertSame(Status::Open, $stripe->execute($payment));
		$this->assertSame('cs_1', $payment->getProviderId());
	}

	/**
	 * Asks for a completed session whose money is on its way: a debit that is processing, a bank transfer that waits for
	 * the customer's bank (`requires_action`).
	 * Why: The customer completed it, the money may arrive for days.
	 */
	#[TestWith(['processing'])]
	#[TestWith(['requires_action'])]
	public function testACompletedSessionIsPendingUntilItsMoneyArrives(string $status): void {
		$stripe = new FakeStripe(['pi_123' => $this->paymentIntent(status: $status)], ['cs_1' => ['id' => 'cs_1', 'object' => 'checkout.session', 'status' => 'complete', 'payment_intent' => 'pi_123']]);
		$payment = $this->storedPayment(Status::Open);
		$payment->setProviderId('cs_1');

		$this->assertSame(Status::Pending, $stripe->fetchStatus($payment)->status);
		$this->assertSame('pi_123', $payment->getProviderId());
	}

	/**
	 * Fetches payments with an open chargeback, an inquiry, a won dispute of a disputed payment and a closed inquiry of
	 * an undisputed one.
	 * Why: Same meaning as the dispute webhooks: a chargeback withdraws the money, an inquiry doesn't, and only a dispute
	 * decided for the seller ends a chargeback. A closed inquiry moved no money and must not be booked as dispute.
	 */
	public function testFetchingAPaymentReportsItsDispute(): void {
		$dispute = fn(string $status) => ['dispute' => ['id' => 'dp_1', 'object' => 'dispute', 'amount' => 4000, 'currency' => 'eur', 'status' => $status]];

		$open = (new FakeStripe(['pi_123' => $this->paymentIntent($dispute('needs_response'))]))->fetchStatus($this->storedPayment(Status::Succeeded));
		$inquiry = (new FakeStripe(['pi_123' => $this->paymentIntent($dispute('warning_needs_response'))]))->fetchStatus($this->storedPayment(Status::Succeeded));
		$won = (new FakeStripe(['pi_123' => $this->paymentIntent($dispute('won'))]))->fetchStatus($this->storedPayment(Status::Disputed));
		$closedInquiry = (new FakeStripe(['pi_123' => $this->paymentIntent($dispute('warning_closed'))]))->fetchStatus($this->storedPayment(Status::Succeeded));

		$this->assertSame([Status::Disputed, 40.0, 'dp_1'], [$open->status, $open->disputedAmount, $open->disputeId]);
		$this->assertSame([Status::Succeeded, false], [$inquiry->status, $inquiry->disputeWon]);
		$this->assertSame([Status::Succeeded, true, 40.0, 'dp_1'], [$won->status, $won->disputeWon, $won->disputedAmount, $won->disputeId]);
		$this->assertSame([Status::Succeeded, false], [$closedInquiry->status, $closedInquiry->disputeWon]);
	}

	/**
	 * Fetches a payment whose card Stripe blocked (waiting for another payment method), the same payment once Stripe
	 * cancelled it a day later, a payment declined by the bank and one still processing.
	 * Why: Without webhooks the caller learns of a failure only at its next check, maybe a day later. Dated by the check,
	 * a blocked first attempt would appear after the customer's successful second one. The failed charge decides time
	 * and reason, not the automatic cancellation.
	 */
	public function testAPaymentWithoutMoneyCarriesTheTimeAndReasonOfItsFailure(): void {
		$failedCharge = fn(string $outcome) => ['status' => 'failed', 'created' => 1000, 'outcome' => ['type' => $outcome]];
		$intent = fn(array $charge, string $status, array $more = []) => ['created' => 900, 'latest_charge' => $charge + $this->paymentIntent()['latest_charge']] + $more + $this->paymentIntent(status: $status);

		$blocked = (new FakeStripe(['pi_123' => $intent($failedCharge('blocked'), 'requires_payment_method')]))->fetchStatus($this->storedPayment());
		$cancelled = (new FakeStripe(['pi_123' => $intent($failedCharge('blocked'), 'canceled', ['canceled_at' => 5000])]))->fetchStatus($this->storedPayment());
		$declined = (new FakeStripe(['pi_123' => $intent($failedCharge('issuer_declined'), 'requires_payment_method')]))->fetchStatus($this->storedPayment());
		$abandoned = (new FakeStripe(['pi_123' => $intent(['status' => 'pending', 'created' => 1200], 'canceled', ['canceled_at' => 5000])]))->fetchStatus($this->storedPayment());

		$this->assertSame([Status::Pending, 1000, WebhookEvent::REASON_BLOCKED], [$blocked->status, $blocked->occurredAt, $blocked->failureReason]);
		$this->assertSame([Status::Failed, 1000, WebhookEvent::REASON_BLOCKED], [$cancelled->status, $cancelled->occurredAt, $cancelled->failureReason]);
		$this->assertSame([Status::Pending, 1000, WebhookEvent::REASON_DECLINED], [$declined->status, $declined->occurredAt, $declined->failureReason]);
		$this->assertSame([Status::Failed, 5000, null], [$abandoned->status, $abandoned->occurredAt, $abandoned->failureReason]);
	}

	/**
	 * Fetches a settled payment and parses a webhook.
	 * Why: Only payments without money movement are dated by a check, the time of a settled one would be a guess. A
	 * webhook is dated by its event, not by its delivery, which may be retried for days.
	 */
	public function testSettledPaymentsHaveNoTimeAndWebhooksTheTimeOfTheirEvent(): void {
		$gateway = new PaymentGateway(Provider::Stripe_Checkout, ['secret_key' => 'sk_test', 'webhook_secret' => self::SECRET]);

		$settled = (new FakeStripe(['pi_123' => $this->paymentIntent()]))->fetchStatus($this->storedPayment());
		$webhook = $gateway->parseWebhook($this->storedPayment(), $this->event('payment_intent.canceled', ['id' => 'pi_123', 'object' => 'payment_intent', 'status' => 'canceled'], 4242));

		$this->assertNull($settled->occurredAt);
		$this->assertSame([Status::Failed, 4242], [$webhook->status, $webhook->occurredAt]);
	}

	/**
	 * A signed event as Stripe sends it.
	 */
	private function event(string $type, array $object, ?int $created = null): RequestInterface {
		$body = json_encode(['id' => 'evt_' . bin2hex(random_bytes(4)), 'object' => 'event', 'type' => $type, 'created' => $created ?? time(), 'data' => ['object' => $object]]);
		$time = time();
		$factory = new Psr17Factory();
		return $factory->createRequest('POST', 'https://example.com/webhook')
			->withHeader('Stripe-Signature', "t=$time,v1=" . hash_hmac('sha256', "$time.$body", self::SECRET))
			->withBody($factory->createStream($body));
	}

	/**
	 * Creates Checkout sessions with items, without items and with items that don't add up to the amount.
	 * Why: The buyer sees what they pay for (an order of several tickets and memberships), each item with its own price
	 * and quantity; without items the page shows the description as before. Items that differ from the amount would
	 * charge something else than the page shows, so they are refused before anything is sent to Stripe.
	 */
	public function testTheCheckoutPageListsTheItems(): void {
		$stripe = new FakeStripe();
		$payment = new Payment();
		$payment->setAmount(45.5);
		$payment->setCurrencyCode('EUR');
		$payment->setDescription('Order O3K7QM');
		$payment->setItems([new Item('Summer camp · Adult', 20.25, 2), new Item('Membership', 5.0)]);
		$this->assertSame('https://checkout.stripe.com/c/pay/cs_1', $stripe->create($payment));
		$this->assertSame('cs_1', $payment->getProviderId());
		$lines = array_map(fn(array $line) => [$line['price_data']['product_data']['name'], $line['price_data']['unit_amount'], $line['quantity']], $stripe->sessions[0]['line_items']);
		$this->assertSame([['Summer camp · Adult', 2025, 2], ['Membership', 500, 1]], $lines);

		$payment->setItems([]);
		$stripe->create($payment);
		$this->assertSame([['name' => 'Order O3K7QM']], array_map(fn(array $line) => $line['price_data']['product_data'], $stripe->sessions[1]['line_items']));
		$this->assertSame(4550, $stripe->sessions[1]['line_items'][0]['price_data']['unit_amount']);

		$payment->setItems([new Item('Summer camp · Adult', 20.25, 2)]);
		try {
			$stripe->create($payment);
			$this->fail('Items that don\'t add up to the amount must be refused');
		} catch (InvalidOptionsException) {
			$this->assertCount(2, $stripe->sessions);
		}
	}
}
