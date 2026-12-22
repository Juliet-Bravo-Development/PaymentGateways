<?php

namespace JBD\PaymentGateways\Providers;

use BackedEnum;
use JBD\PaymentGateways\Exceptions\GatewayException;
use JBD\PaymentGateways\Exceptions\InvalidOptionsException;
use JBD\PaymentGateways\Item;
use JBD\PaymentGateways\Payment;
use JBD\PaymentGateways\ProviderInterface;
use JBD\PaymentGateways\Status;
use JBD\PaymentGateways\WebhookEvent;
use Mollie\Api\Exceptions\ApiException;
use Mollie\Api\Http\Data\Address;
use Mollie\Api\Http\Data\CurrencyMinorUnits;
use Mollie\Api\Http\Data\DataCollection;
use Mollie\Api\Http\Data\Money;
use Mollie\Api\Http\Data\OrderLine;
use Mollie\Api\Http\Requests\CancelPaymentRequest;
use Mollie\Api\Http\Requests\CreatePaymentCaptureRequest;
use Mollie\Api\Http\Requests\CreatePaymentRefundRequest;
use Mollie\Api\Http\Requests\CreatePaymentRequest;
use Mollie\Api\Http\Requests\GetPaymentRequest;
use Mollie\Api\Http\Requests\ReleasePaymentAuthorizationRequest;
use Mollie\Api\MollieApiClient;
use Mollie\Api\Resources\Payment as MolliePayment;
use Psr\Http\Message\RequestInterface;
use Throwable;

/**
 * Mollie Payments API. The provider id is the id of the payment (`tr_…`) and never changes. Test and live mode are chosen
 * by the API key (`test_…`, `live_…`), {@see setSandbox()} has no effect.
 *
 * Options, all optional:
 *  - `payment_method_types`: list of Mollie methods to offer (e.g. `['creditcard', 'ideal']`), without it all methods
 *    enabled in the Mollie dashboard;
 *  - `webhook_url`: Mollie takes the webhook address per payment; without it no webhooks are sent. It must be reachable
 *    from the internet, Mollie rejects localhost;
 *  - `locale`: language of the checkout page, e.g. `de_DE`.
 */
class Mollie extends Base implements ProviderInterface {
	/** Methods that can be authorized first and captured by {@see execute()} (https://docs.mollie.com/docs/place-a-hold-for-a-payment) */
	private const array MANUAL_CAPTURE = ['creditcard', 'mobilepay', 'vipps'];
	/** Refunds that will not reach the customer; all others are paid out or on their way */
	private const array REFUND_VOID = ['failed', 'canceled'];

	/**
	 * Creates a payment. The page lists the payment's items ({@see Payment::setItems()}), without items the description
	 * and the amount. Only the e-mail address of the customer is sent: Mollie wants first and last name separately.
	 *
	 * Mollie sends the buyer to the success url after a failed payment as well, only {@see execute()} tells the result.
	 *
	 * @throws GatewayException
	 * @throws InvalidOptionsException The items don't add up to the amount
	 */
	public function create(Payment $payment): string {
		$currency = $payment->getCurrencyCode();
		$items = $this->_lineItems($payment);
		$email = $payment->getCustomer()->getEmail();
		$methods = array_values((array)($this->options['payment_method_types'] ?? []));

		$created = $this->_call(fn(MollieApiClient $client) => $client->send(new CreatePaymentRequest(
			description: $payment->getDescription(),
			amount: $this->_money($payment->getAmount(), $currency),
			redirectUrl: $this->successUrl,
			cancelUrl: $this->cancelUrl,
			webhookUrl: $this->options['webhook_url'] ?? null,
			lines: empty($items) ? null : new DataCollection(array_map(fn(Item $item) => new OrderLine(
				description: $item->getName(),
				quantity: $item->getQuantity(),
				unitPrice: $this->_money($item->getUnitAmount(), $currency),
				totalAmount: Money::fromMinorUnits($currency, $this->_units($item->getUnitAmount(), $currency) * $item->getQuantity()),
			), $items)),
			billingAddress: $email === '' ? null : new Address(email: $email),
			locale: $this->options['locale'] ?? null,
			method: empty($methods) ? null : $methods,
			metadata: empty($payment->getMetadata()) ? null : $payment->getMetadata(),
			captureMode: !empty($methods) && empty(array_diff($methods, self::MANUAL_CAPTURE)) ? 'manual' : null,
		)));

		$url = $created->getCheckoutUrl();
		if (empty($url)) {
			throw new GatewayException('No checkout link found');
		}
		$payment->setProviderId($created->id);
		return $url;
	}

	/**
	 * Settles the payment: captures an authorized one, all others are only read. Captures are processed asynchronously,
	 * the payment is Pending until Mollie reports it as paid. Calling it again doesn't capture twice.
	 *
	 * @throws GatewayException
	 */
	public function execute(Payment $payment): Status {
		$remote = $this->_getPayment($payment->getProviderId());
		$status = $this->_eventFromPayment($remote)->status;
		if ($status === Status::Authorized) {
			$this->_call(fn(MollieApiClient $client) => $client->send(new CreatePaymentCaptureRequest($remote->id, $remote->description)));
			$remote = $this->_getPayment($remote->id);
			$status = $this->_eventFromPayment($remote)->status;
			if ($status === Status::Authorized) {
				$status = Status::Pending;
			}
		}
		$payment->setAmount((float)$remote->amount->value);
		$payment->setStatus($status);
		return $status;
	}

	/**
	 * Reads the current state of the payment, nothing is captured:
	 *  - open (also after a failed attempt, the buyer may try again): Open; canceled and expired: Cancelled;
	 *  - authorized: Authorized, or Pending once it is being captured;
	 *  - paid: Mollie keeps this status after refunds and chargebacks, so these decide. A chargeback that is not reversed
	 *    is Disputed. Refunds are summed up as soon as Mollie accepted them, failed and canceled ones don't count (a
	 *    refund that fails later lowers the sum). A reversed chargeback is a won dispute
	 *    ({@see WebhookEvent::$disputeWon}), reported on every call: book it once by its id. It can come along with
	 *    refunds, the status is then (Partially)Refunded.
	 *
	 * @throws GatewayException
	 */
	public function fetchStatus(Payment $payment): WebhookEvent {
		$event = $this->_eventFromPayment($this->_getPayment($payment->getProviderId()));
		return $event->status->isSettled() ? $event->withOccurrence(null) : $event;
	}

	/**
	 * Cancels a payment that is not paid yet. An authorization is released, which the bank may process later. Many
	 * methods can't be canceled while the buyer is on their page, such a payment expires by itself.
	 *
	 * @throws GatewayException
	 */
	public function cancel(Payment $payment): void {
		$remote = $this->_getPayment($payment->getProviderId());
		$status = $this->_eventFromPayment($remote)->status;
		if ($status === Status::Authorized) {
			$this->_call(fn(MollieApiClient $client) => $client->send(new ReleasePaymentAuthorizationRequest($remote->id)));
		} elseif ($status !== Status::Cancelled) {
			if (!in_array($status, [Status::Open, Status::Pending], true) || !$remote->isCancelable) {
				throw new GatewayException('Payment cannot be cancelled (current status: ' . self::_value($remote->status) . ')');
			}
			$this->_call(fn(MollieApiClient $client) => $client->send(new CancelPaymentRequest($remote->id)));
		}
		$payment->setStatus(Status::Cancelled);
	}

	/**
	 * Refunds the amount, without amount everything not refunded yet.
	 *
	 * @throws GatewayException
	 */
	public function refund(Payment $payment, ?float $amount = null): void {
		$remote = $this->_getPayment($payment->getProviderId());
		$currency = $remote->amount->currency;
		$total = $this->_units((float)$remote->amount->value, $currency);
		$refunded = $this->_units($this->_refundedTotal($remote) ?? 0.0, $currency);
		$units = is_null($amount) ? $total - $refunded : $this->_units($amount, $currency);
		if ($units <= 0) {
			throw new GatewayException('There is nothing to refund');
		}

		$this->_call(fn(MollieApiClient $client) => $client->send(CreatePaymentRefundRequest::for(
			$remote->id,
			Money::fromMinorUnits($currency, $units),
			$remote->description,
		)));
		$payment->setStatus($refunded + $units >= $total ? Status::Refunded : Status::PartiallyRefunded);
	}

	/**
	 * @throws GatewayException
	 */
	public function getStatusFromWebhook(Payment $payment, RequestInterface|null $request = null): Status {
		return $this->_evaluateWebhook($payment, $request)->status;
	}

	/**
	 * Mollie's webhook only names the payment, its state is read from the API like in {@see fetchStatus()}. An authorized
	 * payment is reported with {@see WebhookEvent::$checkoutCompleted}: {@see execute()} takes the money.
	 *
	 * @throws GatewayException The webhook is about another payment, or the payment can't be read
	 */
	public function parseWebhook(Payment $payment, RequestInterface $request): WebhookEvent {
		return $this->_evaluateWebhook($payment, $request);
	}

	/**
	 * @throws GatewayException
	 */
	private function _evaluateWebhook(Payment $payment, ?RequestInterface $request): WebhookEvent {
		if (self::_idFromBody($this->_getWebhookBody($request)) !== $payment->getProviderId()) {
			throw new GatewayException('The webhook does not belong to this payment');
		}
		return $this->_eventFromPayment($this->_getPayment($payment->getProviderId()));
	}

	public function getProviderIdFromWebhook(RequestInterface $request): ?string {
		return self::_idFromBody((string)$request->getBody());
	}

	public function getProviderIdsFromWebhook(RequestInterface $request): array {
		$id = $this->getProviderIdFromWebhook($request);
		return is_null($id) ? [] : [$id];
	}

	/**
	 * The payment id of the form encoded webhook body (`id=tr_…`), null for anything else.
	 */
	private static function _idFromBody(string $body): ?string {
		parse_str($body, $data);
		$id = $data['id'] ?? null;
		return is_string($id) && preg_match('/^tr_\w+$/D', $id) ? $id : null;
	}

	/**
	 * State of a payment with its captures, refunds and chargebacks, see {@see fetchStatus()}.
	 */
	private function _eventFromPayment(MolliePayment $remote): WebhookEvent {
		$time = fn(?string $date) => is_null($date) || ($unix = strtotime($date)) === false ? null : $unix;
		switch (self::_value($remote->status)) {
			case 'open':
				return new WebhookEvent(Status::Open);
			case 'canceled':
				return new WebhookEvent(Status::Cancelled, occurredAt: $time($remote->canceledAt));
			case 'expired':
				return new WebhookEvent(Status::Cancelled, occurredAt: $time($remote->expiredAt));
			case 'failed':
				$reason = ($remote->details->failureReason ?? null) === 'possible_fraud' ? WebhookEvent::REASON_BLOCKED : WebhookEvent::REASON_DECLINED;
				return new WebhookEvent(Status::Failed, occurredAt: $time($remote->failedAt), failureReason: $reason);
			case 'authorized':
				foreach ($remote->_embedded->captures ?? [] as $capture) {
					if ($capture->status !== 'failed') {
						return new WebhookEvent(Status::Pending, occurredAt: $time($capture->createdAt));
					}
				}
				return new WebhookEvent(Status::Authorized, checkoutCompleted: true, occurredAt: $time($remote->authorizedAt));
			case 'paid':
				return $this->_eventFromPaidPayment($remote, $time);
			default:
				return new WebhookEvent(Status::Pending, occurredAt: $time($remote->createdAt));
		}
	}

	/**
	 * @param callable(?string): ?int $time
	 */
	private function _eventFromPaidPayment(MolliePayment $remote, callable $time): WebhookEvent {
		$refundedTotal = $this->_refundedTotal($remote);
		$open = $reversed = null;
		foreach ($remote->_embedded->chargebacks ?? [] as $chargeback) {
			if (empty($chargeback->reversedAt)) {
				$open = is_null($open) || $time($chargeback->createdAt) > $time($open->createdAt) ? $chargeback : $open;
			} else {
				$reversed = is_null($reversed) || $time($chargeback->reversedAt) > $time($reversed->reversedAt) ? $chargeback : $reversed;
			}
		}
		if (!is_null($open)) {
			return new WebhookEvent(Status::Disputed, refundedTotal: $refundedTotal, disputedAmount: (float)$open->amount->value,
				disputeId: $open->id, occurredAt: $time($open->createdAt));
		}

		$currency = $remote->amount->currency;
		$refunded = $this->_units($refundedTotal ?? 0.0, $currency);
		$occurredAt = [$time($remote->paidAt), $time($reversed?->reversedAt)];
		foreach ($this->_refunds($remote) as $refund) {
			$occurredAt[] = $time($refund->createdAt);
		}
		return new WebhookEvent(
			match (true) {
				$refunded <= 0 => Status::Succeeded,
				$refunded >= $this->_units((float)$remote->amount->value, $currency) => Status::Refunded,
				default => Status::PartiallyRefunded,
			},
			refundedTotal: $refundedTotal,
			disputedAmount: is_null($reversed) ? null : (float)$reversed->amount->value,
			disputeWon: !is_null($reversed),
			disputeId: $reversed?->id,
			occurredAt: max($occurredAt),
		);
	}

	/**
	 * Sum of the refunds that were not failed or canceled, null if there was never a refund.
	 */
	private function _refundedTotal(MolliePayment $remote): ?float {
		if (count($remote->_embedded->refunds ?? []) === 0) {
			return null;
		}
		$currency = $remote->amount->currency;
		$units = array_sum(array_map(fn(object $refund) => $this->_units((float)$refund->amount->value, $currency), $this->_refunds($remote)));
		return (float)Money::fromMinorUnits($currency, $units)->value;
	}

	/**
	 * @return list<\Mollie\Api\Resources\Refund> The refunds that were not failed or canceled
	 */
	private function _refunds(MolliePayment $remote): array {
		$refunds = [];
		foreach ($remote->_embedded->refunds ?? [] as $refund) {
			if (!in_array(self::_value($refund->status), self::REFUND_VOID, true)) {
				$refunds[] = $refund;
			}
		}
		return $refunds;
	}

	/**
	 * The payment with its captures, refunds and chargebacks.
	 *
	 * @throws GatewayException
	 */
	private function _getPayment(string $id): MolliePayment {
		return $this->_call(fn(MollieApiClient $client) => $client->send(new GetPaymentRequest($id, embedCaptures: true, embedRefunds: true, embedChargebacks: true)));
	}

	/**
	 * The SDK reports values it knows as enum and others as string.
	 */
	private static function _value(BackedEnum|string|null $value): string {
		return (string)($value instanceof BackedEnum ? $value->value : $value);
	}

	/**
	 * Amount in the smallest unit as Mollie defines it. {@see _toMinorUnits()} follows Stripe, which differs e.g. for ISK.
	 */
	private function _units(float $amount, string $currency): int {
		return (int)round($amount * 10 ** CurrencyMinorUnits::exponent($currency));
	}

	private function _money(float $amount, string $currency): Money {
		return Money::fromMinorUnits($currency, $this->_units($amount, $currency));
	}

	/**
	 * @param callable(MollieApiClient): mixed $call
	 * @throws GatewayException
	 */
	private function _call(callable $call): mixed {
		try {
			return $call($this->_createClient());
		} catch (ApiException $e) {
			//Without the timestamp and documentation link of getMessage()
			throw new GatewayException($e->plainMessage);
		} catch (Throwable $e) {
			throw new GatewayException($e->getMessage());
		}
	}

	/**
	 * Protected, so tests can replace the client and run everything else for real.
	 */
	protected function _createClient(): MollieApiClient {
		return (new MollieApiClient())->setApiKey($this->credentials['api_key']);
	}
}
