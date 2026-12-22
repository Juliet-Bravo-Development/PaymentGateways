<?php

namespace JBD\PaymentGateways\Tests;

use JBD\PaymentGateways\Providers\Mollie;
use Mollie\Api\MollieApiClient;

/**
 * The real Mollie provider without Mollie: only the SDK client is replaced by the SDK's own fake.
 */
final class FakeMollie extends Mollie {
	public function __construct(private readonly MollieApiClient $client) {
		$this->setOptions([]);
		$this->setSuccessUrl('https://example.com/success');
		$this->setCancelUrl('https://example.com/cancel');
	}

	protected function _createClient(): MollieApiClient {
		return $this->client;
	}
}
