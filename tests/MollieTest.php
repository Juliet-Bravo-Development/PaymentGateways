<?php

namespace JBD\PaymentGateways\Tests;

use JBD\PaymentGateways\Exceptions\GatewayException;
use JBD\PaymentGateways\Item;
use JBD\PaymentGateways\Status;

/**
 * Mollie against its test API. Paying needs a buyer in the browser, see {@see MollieOfflineTest} for what follows.
 */
class MollieTest extends NetworkTestCase {
	/**
	 * Creates a payment with items and reads it back.
	 * Why: Mollie validates the lines and the format of the amounts, and an unpaid payment must not look like paid.
	 */
	public function testACreatedPaymentIsOpen(): void {
		$gateway = $this->mollie();
		$payment = $this->payment(45.50);
		$payment->setItems([new Item('Summer camp', 20.25, 2), new Item('Membership', 5.0)]);

		$url = $gateway->create($payment);

		$this->assertStringStartsWith('https://', $url);
		$this->assertStringStartsWith('tr_', $payment->getProviderId());
		$this->assertSame(Status::Open, $gateway->execute($payment));
		$this->assertSame(Status::Open, $gateway->fetchStatus($payment)->status);
		$this->assertSame(45.50, $payment->getAmount());
	}

	/**
	 * Reads a payment Mollie doesn't know.
	 * Why: The caller must get an error, not a status.
	 */
	public function testAnUnknownPaymentFails(): void {
		$payment = $this->payment();
		$payment->setProviderId('tr_unknown000');
		$gateway = $this->mollie();
		$this->expectException(GatewayException::class);

		$gateway->fetchStatus($payment);
	}
}
