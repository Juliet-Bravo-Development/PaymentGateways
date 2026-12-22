<?php

namespace JBD\PaymentGateways;
enum Provider: string {
	case PayPal_REST = 'paypal_rest';
	case Stripe_Checkout = 'stripe_checkout';
	case Mollie = 'mollie';
	case Offline = 'offline';
}