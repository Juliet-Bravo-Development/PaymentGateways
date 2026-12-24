<?php

namespace JBD\PaymentGateways\Tests;

use JBD\PaymentGateways\Exceptions\GatewayException;
use JBD\PaymentGateways\Providers\Stripe_Checkout;
use Stripe\Checkout\Session;
use Stripe\PaymentIntent;

/**
 * The real Stripe provider without Stripe: only the requests for the payment intent and the Checkout session are replaced, so the mapping of
 * charge, refunds and dispute runs as in production. Creating a Checkout session only records the options it was sent.
 */
final class FakeStripe extends Stripe_Checkout {
	/** @var list<array> Options of the Checkout sessions created, in order */
	public array $sessions = [];

	/**
	 * @param array<string, array> $paymentIntents Payment intents (with expanded `latest_charge.dispute`) by id
	 * @param array<string, array> $checkoutSessions Stored Checkout sessions by id
	 */
	public function __construct(private readonly array $paymentIntents = [], private readonly array $checkoutSessions = []) {
		$this->setCredentials(['secret_key' => 'sk_test', 'webhook_secret' => 'whsec_test']);
	}

	protected function _createSession(array $options): Session {
		$this->sessions[] = $options;
		return Session::constructFrom(['id' => 'cs_' . count($this->sessions), 'url' => 'https://checkout.stripe.com/c/pay/cs_' . count($this->sessions)]);
	}

	protected function _retrievePaymentIntent(string $id): PaymentIntent {
		return PaymentIntent::constructFrom($this->paymentIntents[$id] ?? throw new GatewayException('No such payment_intent'));
	}

	protected function _retrieveSession(string $id): Session {
		return Session::constructFrom($this->checkoutSessions[$id] ?? throw new GatewayException('No such checkout.session'));
	}
}
