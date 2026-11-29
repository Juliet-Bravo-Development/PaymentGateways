<?php

namespace MasterPuffin\PaymentGateways;

use MasterPuffin\PaymentGateways\Exceptions\InvalidOptionsException;

/**
 * One line of a payment as the buyer sees it on the provider's page (Stripe Checkout `line_items`, PayPal
 * `purchase_units[].items`), see {@see Payment::setItems()}. The unit amount is what one piece costs after discounts, in
 * the payment's currency; the items of a payment add up to its amount.
 */
class Item {
	/**
	 * @throws InvalidOptionsException The name is empty, the unit amount negative or the quantity below 1
	 */
	public function __construct(private readonly string $name, private readonly float $unitAmount, private readonly int $quantity = 1) {
		if (trim($name) === '') {
			throw new InvalidOptionsException('An item needs a name');
		}
		if ($unitAmount < 0) {
			throw new InvalidOptionsException('The unit amount of an item can not be negative');
		}
		if ($quantity < 1) {
			throw new InvalidOptionsException('The quantity of an item must be at least 1');
		}
	}

	public function getName(): string {
		return $this->name;
	}

	public function getUnitAmount(): float {
		return $this->unitAmount;
	}

	public function getQuantity(): int {
		return $this->quantity;
	}
}
