# Payment Gateways
Integrate payments with just a few lines of code.

## Why does this exist?
There are two main reasons which no other payment library offered which made me write this library:
1. I want a unified approach to process payments from different payment providers. This means I want to always call the same function in the same order regardless of the process of the payment provider.
   This rules out using the libraries of the payment providers on their own. This also rules out [Omnipay](https://omnipay.thephpleague.com).
2. It should be simple to use and shouldn't require a framework like Laravel or Symfony.
   This rules out [Payum](https://github.com/Payum/Payum).

## What does it do?
It creates the payment and returns the redirection url to the payment provider.
After the payment provider redirects back to your site, this will verify the payment has been made.
It will also handle incoming webhooks, verify them and return the payment status.

## What does it not do?
Saving the payments. You have to save the payment before redirecting to the payment provider and retrieve it to verify the payment.

## Which gateways are supported?
Currently [Stripe Checkout](#stripe-checkout), [PayPal REST](#paypal-rest) and [Mollie](#mollie).

## Should I use this?
If you just want to integrate payments, then yes. If you need any more functionality, like subscriptions or more gateways I would suggest taking a look at [Payum](https://github.com/Payum/Payum).

## Can you give me an example?
Sure!

First create a payment and set its data
```
$payment = new Payment();
$payment->setAmount(123.45);
$payment->setCurrencyCode('EUR');
$payment->setDescription('Test payment');
$payment->getCustomer()->setName('John Doe');
$payment->getCustomer()->setEmail('john@doe.com');
```

To show the buyer what they pay for, give the payment its items (name, price of one piece after discounts,
quantity). The provider's page lists them instead of one line with the description; they must add up to the
amount, otherwise `create()` throws an `InvalidOptionsException`. Item names are cut to 127 characters.
```
$payment->setItems([new Item('Summer camp · Adult', 113.45), new Item('Membership', 5.0, 2)]);
```

Then make a gateway. Each provider needs its own credentials and has its own options, see [Providers](#providers). If
credentials are missing, this library will throw an exception.
```
$gateway = new PaymentGateway(
    Provider::Stripe_Checkout,
    ['secret_key' => 'sk_test_abc', 'webhook_secret' => 'whsec_abc'],
    ['payment_method_types' => ['card']]
);
$gateway->setSuccessUrl('https://www.example.com/success');
$gateway->setCancelUrl('https://www.example.com/cancel');
```
Now create the payment at the provider. This will return the redirection url to the payment provider.
```
$redirectUrl = $gateway->create($payment);
```
Also save the payment somewhere, for example to a database. `create()` also updated the providerId of the payment, which
will be needed later to verify the payment. Then redirect to the redirectUrl.

After the user has been redirected back to your site, make the same gateway again and execute/capture and verify the
payment.
```
$result = $gateway->execute($payment);
```
You can now use the result (which can be different e.g. succeeded, pending or failed). Save the payment again, its
providerId may have changed. It is best practice to check if the cart has been modified during the checkout process, by
comparing `$payment->getAmount()` with the amount of the cart.

## Webhooks
Look the stored payment up by the ids the webhook names, most specific first, then let the gateway verify and parse it:
```
foreach ($gateway->getProviderIdsFromWebhook($request) as $id) { // PSR-7 request, not verified yet
    $payment ??= findStoredPayment($id);
}
$event = $gateway->parseWebhook($payment, $request);
```
Pass the payment with its stored status (read it under the lock you process the payment with), the answer may depend on
it. If you only need the status, `getStatusFromWebhook($payment, $request)` returns just that.

| Field of `$event` | Meaning |
|---|---|
| `status` | Status after the event, the stored one if the event doesn't change it |
| `refundedTotal` | Sum of all refunds, null if unknown |
| `disputedAmount` | Amount of the chargeback, null if unknown. With `disputeWon` the amount that comes back, null if no funds were withdrawn |
| `disputeId` | The provider's id of the dispute |
| `disputeWon` | The dispute was closed in favour of the seller |
| `checkoutCompleted` | The customer finished the checkout but the payment is not settled: call `execute()`, also when the customer never returns to your site |
| `occurredAt` | Unix time at which the status came about at the provider, null if unknown |
| `failureReason` | Why the latest attempt to pay failed, null if nothing failed or it is unknown |

Amounts are in the major unit of the currency.

`Status::supersedes()` tells whether a reported status is outdated, webhooks arrive in any order.

### Disputes
Only end a chargeback in your ledger with `disputeWon`: a `Succeeded` without it is no decision about a dispute, e.g. a
redelivered success event. Disputes are reported repeatedly and in any order, so book each one once by its `disputeId`.

### Time and reason of a status
For webhooks `occurredAt` is the time of the event. `fetchStatus()` tells it only for payments without money movement
(`Pending`, `Authorized`, `Failed`, `Cancelled`). Store it with the status: without webhooks a failure may only be noticed
a day later, and dated by your check it would appear after things that happened before it.

`failureReason` is `WebhookEvent::REASON_BLOCKED` (the provider refused the payment as too risky, e.g. Stripe Radar) or
`WebhookEvent::REASON_DECLINED` (bank or card issuer).

## Without webhooks
`fetchStatus($payment)` reads the current state of a stored payment and returns a `WebhookEvent` like `parseWebhook()`,
without changing anything (no capture). Use it to settle pending payments (e.g. Stripe SEPA, PayPal eCheck) on a schedule
or when staff check a payment by hand. It may replace the providerId of the payment, so save it afterwards.

## Providers
### Stripe Checkout
```
$gateway = new PaymentGateway(
    Provider::Stripe_Checkout,
    ['secret_key' => 'sk_test_abc', 'webhook_secret' => 'whsec_abc'],
    ['payment_method_types' => ['card']]
);
```
Both credentials are required. The secret key decides between test and live mode, `setSandbox()` has no effect.

| Option | Meaning | Default |
|---|---|---|
| `payment_method_types` | [Stripe's names](https://docs.stripe.com/payments/payment-methods/payment-method-support) of the methods to offer | chosen by Stripe |

A Stripe customer with the customer's name and e-mail address is created for every payment that has an e-mail address, so
the dashboard shows them for every payment method (Klarna and SEPA Direct Debit collect none themselves). A returning
buyer gets a new customer each time.

#### Paying
The providerId is first the Checkout session (`cs_...`). Once the customer completed it, `execute()` and `fetchStatus()`
replace it with the payment intent (`pi_...`).
`execute()` returns `Open` for a session the customer has not completed (also after an aborted or failed attempt, it can
still be paid) and `Cancelled` for an expired one. A payment that
was refunded or disputed meanwhile is returned as such (the payment intent stays `succeeded` after a refund).

If `payment_method_types` lists only methods that can be captured later, the payment is only authorized and `execute()`
captures it. Otherwise (e.g. with SEPA debit, or without the option) the money is taken as soon as the customer pays. To
avoid that, offer only methods that can be captured later. See the
[Stripe Docs](https://docs.stripe.com/payments/payment-methods/payment-method-support) for more info.

A payment whose card failed stays `Open`, the customer can try another payment method. A day later Stripe cancels it
(`Failed`); `fetchStatus()` then reports the time and reason of the failed charge.

#### Cancelling and refunding
`cancel()` expires an open session or cancels a payment that is not captured yet. `refund()` without amount refunds what
is not refunded yet.

#### Webhooks and disputes
Events are verified with the webhook secret. They don't tell the `failureReason`. `checkout.session.completed` is reported
with `checkoutCompleted`.

For disputes, subscribe to `charge.dispute.created`, `charge.dispute.updated`, `charge.dispute.funds_withdrawn` and
`charge.dispute.closed`. `disputeWon` is reported for a `charge.dispute.closed` that is won or `warning_closed`. It can
arrive before its `charge.dispute.created`: a lost closing is reported as `Disputed` with its amount, a won one with the
amount that came back, so a dispute whose opening never arrived can still be booked.

An inquiry (status `warning_*`) withdraws no funds and keeps the payment's status; it becomes a chargeback when Stripe
updates the same dispute to `needs_response` (`charge.dispute.updated`, `charge.dispute.funds_withdrawn`).

`fetchStatus()` reports refunds with their sum and the dispute of the charge.

### PayPal REST
```
$gateway = new PaymentGateway(
    Provider::PayPal_REST,
    ['client_id' => 'abc', 'client_secret' => 'def'],
    ['application_context' => ['brand_name' => 'My shop', 'locale' => 'de-DE']]
);
$gateway->setSandbox(true);
```
Both credentials are required. Call `setSandbox(true)` to use PayPal's sandbox, the default is live.

| Option | Meaning | Default |
|---|---|---|
| `application_context` | `brand_name` and `locale` of PayPal's page, both optional | chosen by PayPal |

#### Paying
The providerId is the order until `execute()` authorizes and captures it, then the capture. PayPal reserves nothing before
that, and an order expires by default 3 hours after it was created.

For a payment that is still `Open` (not executed) `fetchStatus()` reads the order: `Open` until the buyer approved it,
`Authorized` once approved (call `execute()` to take the money), `Cancelled` if it was voided or expired, and for an order
executed meanwhile the state of its capture. This lets a schedule complete payments of buyers who approved at PayPal but
never returned.

#### Cancelling and refunding
`cancel()` voids an authorization. An order that was not executed has none yet, it expires by itself. `refund()` without
amount refunds the full amount of the payment, so pass the amount if a part was refunded before.

#### Webhooks and disputes
Incoming PayPal webhooks can't be securely verified without preventing MITM attacks, so the payload is never trusted: the
status of the capture, the refund total and the dispute with its id and amount are read from the PayPal API. Events don't
tell the `failureReason`.

For dispute events `Disputed` is only reported if the dispute is unresolved and belongs to the payment's capture. A
resolved dispute returns the status of the capture. A capture stays `COMPLETED` while it is disputed, so for a payment
stored as `Disputed` a completed capture is only reported as `Succeeded` (with `disputeWon`) for a dispute of this capture
that the API confirms as resolved in favour of the seller (`dispute_outcome.outcome_code` `RESOLVED_SELLER_FAVOUR`,
`RESOLVED_WITH_PAYOUT`, `CANCELED_BY_BUYER` or `DENIED`); every other event keeps it `Disputed`.

The PayPal [Server SDK](https://github.com/paypal/PayPal-PHP-Server-SDK) has no disputes API, so the dispute check calls
it directly with the SDK's OAuth token (requires `ext-curl`).

`fetchStatus()` reports the capture's status, the refund sum only for a complete refund. A disputed payment stays
`Disputed`, only the webhook ends it. For a pending or declined capture `occurredAt` is the time of its last change.

### Mollie
```
$gateway = new PaymentGateway(Provider::Mollie, ['api_key' => 'test_abc'], [
    'payment_method_types' => ['creditcard', 'ideal'],
    'webhook_url' => 'https://www.example.com/webhook',
    'locale' => 'de_DE',
]);
```
The API key is required. It decides between test (`test_...`) and live mode (`live_...`), `setSandbox()` has no effect.
All options are optional.

| Option | Meaning | Default |
|---|---|---|
| `payment_method_types` | [Mollie's names](https://docs.mollie.com/reference/create-payment) of the methods to offer | all methods enabled in the Mollie dashboard |
| `webhook_url` | Where Mollie sends the webhooks of this payment, must be reachable from the internet (not localhost) | no webhooks |
| `locale` | Language of the checkout page | chosen by Mollie |

Only the customer's e-mail address is sent to Mollie, not the name. Methods that need a postal address (e.g. Klarna,
Billie, in3, Riverty) are not supported.

#### Paying
Mollie sends the buyer to the success url after a failed payment as well, so always check the result of `execute()`. With
more than one method to choose from, the payment stays `Open` after a failed attempt and the buyer can try again. An
expired payment is `Cancelled`.

If `payment_method_types` lists nothing but `creditcard`, `mobilepay` and `vipps`, the payment is only authorized and
`execute()` captures it. It may return `Pending` until Mollie has processed the capture; calling it again doesn't capture
twice. An authorization that is not captured in time expires. With any other selection the money is taken as soon as the
buyer pays.

#### Cancelling and refunding
`cancel()` releases an authorization, or cancels an unpaid payment if Mollie allows it. Mollie refuses it e.g. while the
buyer has not chosen a method yet; `cancel()` then throws a `GatewayException` and the payment expires by itself.

`refund()` without amount refunds what is not refunded yet. A refund counts as soon as Mollie accepts it. If it fails
later, `$event->refundedTotal` gets lower and the status goes back, e.g. from `Refunded` to `Succeeded`.
`Status::supersedes()` takes that for an outdated report, so compare `refundedTotal` as well.

#### Webhooks and disputes
Webhooks are only sent with the option `webhook_url`. They only name the payment, its state is read from the Mollie API,
so `parseWebhook()` and `fetchStatus()` report the same status. An authorized payment is reported with `checkoutCompleted`. A
failed payment always has a `failureReason`.

A chargeback is reported as `Disputed`, a reversed one with `disputeWon`. Mollie only tells the current state, so
`disputeWon` is repeated by every later webhook and `fetchStatus()`. If the payment also has refunds, it comes with
`PartiallyRefunded` or `Refunded` instead of `Succeeded`.

## Tests
Stripe and PayPal are tested against the real test APIs (`tests/StripeTest.php`, `tests/PayPalTest.php`, base
`tests/NetworkTestCase.php`), Mollie only as far as creating and reading an unpaid payment (`tests/MollieTest.php`). They run only with credentials in the environment and are skipped otherwise:
```
export STRIPE_TEST_SECRET_KEY=sk_test_...
export PAYPAL_SANDBOX_CLIENT_ID=...
export PAYPAL_SANDBOX_SECRET=...
export MOLLIE_TEST_API_KEY=test_...
vendor/bin/phpunit
```
Only test objects are created: Stripe payments with test cards and the test IBAN, PayPal payments with sandbox cards
(card processing must be enabled for the sandbox app), Mollie payments nobody pays. The Stripe Checkout page and PayPal's approval page need a buyer
in the browser, so their payments are made through the API. Stripe webhooks are the real events from the Events API, PayPal
webhooks the payloads of PayPal's webhook simulator. A full run takes a few minutes, it waits for Stripe's events and
disputes.

Offline (`*OfflineTest.php`, `StatusTest.php`) is only what the providers can't produce on request: a completed Stripe
Checkout, closed Stripe disputes, PayPal disputes, the return after a PayPal approval, rare capture statuses and failures (`tests/FakePayPal.php`
replaces PayPal's SDK client). A Mollie payment can only be paid in the browser, so capture, refunds,
chargebacks, cancelling and webhooks are tested offline with the fake client of Mollie's SDK (`tests/FakeMollie.php`).

# Development
To release
```
git add -A && git commit -m "4.5.0" && git tag 4.5.0 && git push origin master 4.5.0
```