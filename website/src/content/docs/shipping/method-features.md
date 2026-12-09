---
title: Method features
description: Switch optional capabilities on for a shipping method.
---

In this page you will learn the optional features a shipping method can declare, what each one adds to the merchant's settings and to the cart, and the code that switches it on.

Every feature is **off** until the method declares it. Most add a field to the method's instance form, in the shipping zone, and the framework then does the work around that field, so your `rate_package()` stays short. Declare a feature the way [Methods & rates](../methods-and-rates/#declare-features) describes: assign `$this->supports` before `parent::__construct()`, or call `add_support()` after it.

| Feature | Merchant sees | You write |
|---|---|---|
| [`FEATURE_MARKUP`](#markup) | A markup, fixed or a percentage, and what the percentage is of. | Nothing. The framework adds it. |
| [`FEATURE_FREE_SHIPPING`](#free-shipping) | Free delivery from an order amount, and by a free-shipping coupon. | Nothing. The framework makes the rate free. |
| [`FEATURE_ROUNDING`](#rounding) | A rounding mode and a step. | Nothing. The framework rounds the rate. |
| [`FEATURE_DELIVERY_TIME`](#delivery-time) | Whether the delivery period is shown, and extra days. | Report the carrier's days on the rate. |
| [`FEATURE_COST_LIMITS`](#cost-limits) | A minimum and a maximum delivery cost. | Nothing. The framework clamps the rate. |
| [`FEATURE_ORDER_AMOUNT_LIMITS`](#order-amount-limits) | A minimum and a maximum order amount. | Nothing. The framework hides the method outside them. |
| [`FEATURE_INSURANCE`](#insurance) | A choice of when to insure the shipment. | Read the insurance decision. |
| [`FEATURE_FEE_PAYMENTS`](#fee-by-payment-method) | A list of payment methods the fee applies to. | Ask whether the fee applies. |
| [`declares_delivery_on_receipt()`](#delivery-paid-on-receipt) | Nothing in the method. The option is in the payment method's settings. | Declare it, and export the amount. |
| [`FEATURE_CITY_LIMIT`](#city-limit) | A list of cities where the method is available or unavailable. | Nothing. |
| [`FEATURE_BOX_PACKING`](#box-packing) | A packing mode. | Use the packed parcels. |
| [`FEATURE_SHIPPING_CLASSES`](#shipping-classes) | A shipping class the method is limited to. | Nothing. |
| [`declare_services()`](#additional-services) | A list of additional services to tick. | Return the services. |
| [`show_if`](#show-a-field-only-when) on a field | A field that appears only when another setting has a value. | Add a rule to the field. |

The examples below show the part of a method class that each feature touches. [Putting it together](#putting-it-together) shows them in one complete class.

## Price features

Four features give the merchant the price controls a shop expects from every carrier: a markup, free delivery, rounding and the delivery period. Declare the ones your method needs. Each adds its own fields to the method's settings, and the framework applies them to the rate your `rate_package()` returns. Your code returns the carrier's own price and nothing else.

The framework applies them in a fixed order:

1. The carrier's price, as `rate_package()` returned it.
2. The markup.
3. Free delivery. A free rate is 0, whatever the markup said.
4. Rounding. A free rate stays 0.
5. The box cost, when the method packs boxes.
6. The [cost limits](#cost-limits), when declared. A free rate is never raised to the minimum.
7. Rounding to kopecks, for every method, whether it declares a price feature or not (since 2.1.39).

The last step rounds the customer's cost to two decimals, a half going up (`191.585` is `191.59`) on every PHP version; PHP's own `round()` answers differently since 8.4. In a per-item cost array each part is rounded and the parts still add up to the rounded total. The carrier's price stays as quoted. If your plugin rounds money itself, use `Shipping_Helper::round_half_up( $amount )`.

The order amount that free delivery, a percentage markup and the [order-amount limits](#order-amount-limits) are measured on is the cart subtotal less the coupon discounts — the way WooCommerce's own Free shipping measures it. With prices shown including tax, the tax on the discount is taken off too. It is the same amount with a coupon and without one. The one exception is the free-delivery threshold, which the merchant can switch to the subtotal before discounts (see below).

### A buyer who pays in another currency

A multi-currency plugin puts the buyer's currency on the shipping package, while the merchant's threshold and limits are in the shop currency, and the plugin converts the finished rate afterwards. While the active currency (`get_woocommerce_currency()`) differs from the shop's `woocommerce_currency` option, the framework measures the free-delivery threshold and the order-amount limits on shop-currency amounts. Nothing to do for that.

The package your `rate_package()` receives is converted only if the method asks for it. Without the declaration it carries the buyer's amounts, and so do a percentage markup on the order amount, the declared value and everything else you read from it. To work in the shop currency, declare:

```php
$this->supports[] = self::FEATURE_SHOP_CURRENCY;
```

**The contract of that declaration:** `contents_cost`, `cart_subtotal` and the money values of every `contents` line arrive in the shop currency, and you quote in the shop currency. If the carrier's calculator takes a currency, send the one `get_option( 'woocommerce_currency' )` names, never `get_woocommerce_currency()` (that is the buyer's), or the declared value goes out in the wrong currency and the returned cost is converted a second time. The products on the lines still answer `get_price()` in the buyer's currency.

FOX — Currency Switcher works without any code. For another plugin, convert the amount yourself:

```php
add_filter( 'woodev_shipping_amount_in_shop_currency', function ( float $converted, float $buyer_amount ): float {
	return my_currency_to_shop_currency( $buyer_amount );
}, 10, 2 );
```

### Exporting an order placed in another currency

Such an order stores the buyer's amounts. They are converted by the exchange rate saved in the order itself, never by today's. FOX saves it without any code; another plugin names it — how many units of the order currency one unit of the shop currency was worth:

```php
add_filter( 'woodev_shipping_order_currency_rate', function ( ?float $rate, WC_Order $order ): ?float {
	$saved = $order->get_meta( '_my_currency_rate' );

	return is_numeric( $saved ) ? (float) $saved : $rate;
}, 10, 2 );
```

For a method that declares `FEATURE_SHOP_CURRENCY`, `resolve_insurance_for_order()` and `resolve_services_for_order()` value the order in the shop currency. Everything your order request reads off the order itself is still in the order currency, so convert it:

```php
use Woodev\Framework\Shipping\Order\{Carrier_Order_Lines, Order_Currency};

// Item prices, ready for the carrier.
$lines = Carrier_Order_Lines::from_order_in_shop_currency( $order );

// Any other amount.
$shipping = Order_Currency::to_shop( $order, (float) $order->get_shipping_total() );
```

The base export (`Abstract_Shipment_Handler::export()`) refuses, with a message for the merchant, a foreign-currency order that is paid on receipt, and one without a saved rate when the method takes shop-currency amounts. If your plugin creates shipments by a path of its own, ask `Order_Currency::export_refusal( $order )` there.

So that a shop never takes such an order, checkout does not offer payment on receipt for it either: while a framework delivery method is chosen and the buyer pays in another currency (when an existing order is paid, on the pay-for-order page or through the Store API, while that order is in another currency), the gateways of `woodev_shipping_insurance_cod_gateways` are removed from classic and block checkout. This needs the plugin's `Checkout_Handler`. It happens after `woodev_shipping_available_payment_gateways`, so that filter cannot bring them back. Shops with one currency and delivery methods of other plugins are not affected.

An order that keeps no usable rate is never converted by guess: `Order_Currency::to_shop()`, `from_shop()`, `Carrier_Order_Lines::from_order_in_shop_currency()` and, for a method with the declaration, the two `resolve_*_for_order()` calls throw `UnexpectedValueException` with a message for the merchant.

The admin order wizard edits such an order in its own currency. A method with the declaration is asked in the shop currency and its prices are shown converted back; without a saved rate it offers no tariff and says why. A method without it is asked with the order's amounts. Adding a product to a saved order without a rate needs its price typed in the order currency.

```php
<?php
// In the constructor of your method, before parent::__construct():
$this->supports = [
	self::FEATURE_MARKUP,
	self::FEATURE_FREE_SHIPPING,
	self::FEATURE_ROUNDING,
	self::FEATURE_DELIVERY_TIME,
	self::FEATURE_COST_LIMITS,
	self::FEATURE_ORDER_AMOUNT_LIMITS,
];
```

A method that declares none of them gets no new field, and its price is what `rate_package()` returned, in whole kopecks.

### Markup

`FEATURE_MARKUP` adds a markup to the carrier's price.

- **The merchant sees** «Наценка» (Markup), where `100` is an amount and `10%` is a percentage, and «База процента наценки» (Base of the percentage): «Стоимость заказа» (Order amount, the default) or «Стоимость доставки» (Delivery cost).
- **The framework does** the arithmetic. With [`FEATURE_FEE_PAYMENTS`](#fee-by-payment-method) declared too, the markup applies only for the payment methods the merchant chose there.

```php
<?php
// In the constructor of your method, before parent::__construct():
$this->supports = [ self::FEATURE_MARKUP, self::FEATURE_FEE_PAYMENTS ];
```

The values are stored in the instance options `fee` and `fee_type` (`order` or `shipping`).

### Free shipping

`FEATURE_FREE_SHIPPING` makes the rate free.

- **The merchant sees** «Бесплатная доставка от» (Free delivery from), an order amount, and, while the shop uses coupons, «Порог до скидки» (Threshold before the discount) and «Купон на бесплатную доставку» (Free-shipping coupon).
- **The framework does** the check. An order amount above the threshold makes the rate free; by default the amount is the one after the coupon discounts, so a coupon that takes the order under the threshold makes delivery paid. With «Порог до скидки» ticked, only the threshold is compared with the subtotal before the discount; the markup and the order-amount limits stay on the amount after it. Exactly at the threshold the carrier's price is quoted as it is, without the markup. With the coupon option on, an applied coupon that grants free shipping makes the rate free too.

```php
<?php
// In the constructor of your method, before parent::__construct():
$this->supports = [ self::FEATURE_FREE_SHIPPING ];
```

The values are stored in `free_cost` (empty means no threshold), `free_before_discount` (`yes` or `no`, off unless the merchant ticks it — before 2.1.9 the threshold was always compared with the subtotal before the discount while a coupon was applied) and `coupon_free_shipping` (`yes` or `no`). Read the threshold with `get_free_shipping_threshold()`, which returns `0.0` when there is none.

### Rounding

`FEATURE_ROUNDING` rounds the price the customer sees.

- **The merchant sees** «Округление цены» (Rounding): no rounding, up, down or to the nearest value, and «Шаг округления цены» (Rounding step): tens, hundreds or whole units.
- **The framework does** the rounding after the markup and free delivery, and before the cost limits.

```php
<?php
// In the constructor of your method, before parent::__construct():
$this->supports = [ self::FEATURE_ROUNDING ];
```

The values are stored in `round_cost` (`none`, `ceil`, `floor` or `round`) and `round_cost_range` (`10`, `100` or `round`). The same rounding is available on its own as `Shipping_Helper::round_cost_to_step( $cost, $mode, $step )`.

### The carrier's price

A rate remembers the cost it was first built with as the carrier's price, `$rate->get_carrier_cost()`. The markup, free shipping, rounding, the box cost and the cost limits change the customer's cost with `with_cost()` and leave that value alone. The order wizard records it as the shop's own cost when the shop pays for a delivery, so build the rate with what the carrier asks and adjust it with `with_cost()`. If the carrier will charge something else than the amount the rate is built with — insurance the shop pays and the quote leaves out — name it:

```php
<?php
// The quote shown to the customer is 300; the carrier will charge the shop 318.
$rate = new Shipping_Rate( $this->id, $this->get_rate_id(), $this->get_title(), 300 );

return $rate->with_carrier_cost( 318 );
```

### Delivery time

`FEATURE_DELIVERY_TIME` lets the merchant control the delivery period shown with the rate.

- **The merchant sees** «Срок доставки» (Delivery time), a switch that shows the period to the customer, on by default, and «Добавочные дни доставки» (Extra delivery days), for example the days the shop needs to assemble the order.
- **You write** the carrier's period, in days, on the rate with `with_delivery_days( $min, $max )`. The framework adds the extra days to both ends and writes the rate's delivery time, or shows none when the merchant switched it off.

```php
<?php
// In rate_package(), when the carrier reported a period of 2 to 4 days:
$rate = new Shipping_Rate( $this->id, $this->get_rate_id(), $this->get_title(), $cost );

return $rate->with_delivery_days( 2, 4 );
```

The values are stored in `show_delivery_time` (`yes` or `no`) and `additional_time` (whole days). A method that reports days without declaring the feature still gets them shown, without extra days. A period of 0 days at both ends is not shown.

### Keeping your plugin's own option keys

The option keys above are the ones the existing carrier plugins already store, so a plugin that moves to these features keeps its merchants' settings. If your plugin stored the same setting under another key, redefine the constant in your method class, and the framework reads and saves that key instead:

```php
<?php
use Woodev\Framework\Shipping\Shipping_Method_Courier;

final class My_Carrier_Express_Method extends Shipping_Method_Courier {

	/** The key this plugin's merchants already have the threshold under. */
	const OPTION_FREE_SHIPPING_FROM = 'free';
}
```

Every option of these features has such a constant: `OPTION_MARKUP`, `OPTION_MARKUP_BASE`, `OPTION_FREE_SHIPPING_FROM`, `OPTION_FREE_SHIPPING_COUPON`, `OPTION_ROUNDING`, `OPTION_ROUNDING_STEP`, `OPTION_SHOW_DELIVERY_TIME`, `OPTION_EXTRA_DELIVERY_DAYS`, `OPTION_MIN_ORDER_AMOUNT` and `OPTION_MAX_ORDER_AMOUNT`. Only the key changes; the stored values must have the format described above.

## Cost limits

`FEATURE_COST_LIMITS` is for a carrier whose price is **calculated**, usually by its API.

- **The merchant sees** two fields: «Минимальная стоимость доставки» (Minimum delivery cost) and «Максимальная стоимость доставки» (Maximum delivery cost). An empty field means no limit.
- **The framework does** the clamping, as the last step of the calculation: after your fee, the [price features](#price-features) and the box cost. Equal limits make the price fixed, which is why there is no separate "fixed price" option. A rate of zero or less stays as it is, so a free rate is never raised to the minimum.

```php
<?php
// In the constructor of your method, before parent::__construct():
$this->supports = [ self::FEATURE_COST_LIMITS ];
```

The values are stored in the instance options `min_cost` and `max_cost`. Read them with `get_min_cost()` and `get_max_cost()`, which return a float or `null`. If you need the limited number earlier than the end of the calculation, call `apply_cost_limits( $cost )`. Calling it twice is harmless.

Do not declare this feature when the merchant types the price themselves. A limit on a price the merchant already controls only gets in the way.

## Order-amount limits

`FEATURE_ORDER_AMOUNT_LIMITS` keeps the method away from orders that are too small or too large for the carrier.

- **The merchant sees** «Минимальная сумма заказа» (Minimum order amount) and «Максимальная сумма заказа» (Maximum order amount). An empty field, or 0, means no limit.
- **The framework does** the hiding. The method is not offered when the order amount is below the minimum or above the maximum; an amount equal to a limit is allowed. The check runs before the rate cache, the packing and any call to the carrier, so an order outside the limits never costs a request.
- **You write** nothing.

The order amount is the cart subtotal less the coupon discounts, the same amount the markup uses; it does not depend on the free-delivery threshold option. Before 2.1.9 it was the subtotal before the discounts, so a coupon that takes a 1000 order down to 400 now hides a method with a minimum of 500. A package that has no cart behind it (the admin order wizard) is measured on its own subtotal.

```php
<?php
// In the constructor of your method, before parent::__construct():
$this->supports = [ self::FEATURE_ORDER_AMOUNT_LIMITS ];
```

The values are stored in `min_order_cost` and `max_order_cost`. Read them with `get_min_order_amount()` and `get_max_order_amount()`, which return a float, `0.0` meaning no limit. These are limits on the **order**. [Cost limits](#cost-limits) bound the **delivery price** instead; the two do not affect each other.

## Insurance

`FEATURE_INSURANCE` lets the merchant decide when a shipment is insured, and gives you one decision to read for the quote and the export.

- **The merchant sees** «Учитывать страховку» (Include insurance) with three choices: «Нет» (No), «Всегда» (Always) and «Только при оплате при получении» (Only for payment on receipt).
- **You choose** the default for a method that has not been saved yet by overriding `get_default_insurance_mode()`. It returns one of `INSURANCE_NONE`, `INSURANCE_ALWAYS` or `INSURANCE_DELIVERY_PAYMENT`. Return `INSURANCE_ALWAYS` when the carrier charges for insurance anyway, so the price is honest.

Read the decision in two places, with the same rule on both ends:

```php
<?php
// While quoting, in rate_package():
$insurance = $this->resolve_insurance_for_package( $package );

// While exporting an order to the carrier:
$insurance = $this->resolve_insurance_for_order( $order, $items );

// Both return [ 'enabled' => bool, 'declared_value' => float ].
// The declared value is 0.0 when insurance is off.
```

The declared value is the value of the goods after discounts, without tax, shipping and fees, in the store currency (for an order placed in another currency see [exporting such an order](#exporting-an-order-placed-in-another-currency)). The carrier's API owns any conversion to its own currency. `$items` is optional: pass the shipment's product lines for a split order, or leave it out for the whole order.

"Payment on receipt" means the gateways returned by the filter `woodev_shipping_insurance_cod_gateways`, which defaults to `[ 'cod' ]`. The same list decides the `cod` flag of the [rate cache](../methods-and-rates/#cache-rates) key. Add the id of another cash-on-delivery gateway there:

```php
<?php
add_filter(
	'woodev_shipping_insurance_cod_gateways',
	static function ( array $gateways ): array {
		$gateways[] = 'my_cash_gateway';

		return $gateways;
	}
);
```

Before a customer has chosen a payment method, the conditional mode counts as off. The outcome of the decision is part of the default [rate cache](../methods-and-rates/#cache-rates) key.

Two things to know when you move a carrier from an older plugin onto this feature:

- **The declared value is measured differently.** An older plugin may have sent the cart total before discounts. This feature sends the value after discounts, without tax. The insured amount, and so the insurance charge, can be lower for an order with a coupon. That is intended, not a regression.
- **The admin order wizard re-prices after the payment step.** The wizard quotes the tariffs in its delivery step, before the manager chooses the payment method, so that first quote counts the conditional mode as off. When the manager then picks a payment method, the wizard asks the same tariff again with that method, the way the checkout does, and shows the new delivery price if it changed (for example "350 ₽ → 420 ₽"). The insurance, a fee limited to some payment methods and a price your carrier declares payment-dependent are all in that second quote. For a pickup tariff the wizard also sends the pickup point the manager chose, and a carrier that prices by point reads it from `Pickup_Handler::get_selected_point_for_method()`, the call it already uses at the checkout. A carrier that reads the chosen point any other way quotes without it. If the quote fails, the wizard keeps the earlier price and warns the manager, and the order can still be saved. A delivery price the manager typed by hand is left as typed, whatever the second quote says.

## Fee by payment method

`FEATURE_FEE_PAYMENTS` lets a merchant charge a handling fee only when the customer pays in certain ways, such as cash on delivery.

- **The merchant sees** «Оплата с наценкой» (Fee for payment methods), a list of the store's payment gateways. An empty list means the fee always applies. With a list, the fee applies only when the customer has chosen one of those gateways.
- **The framework does** the hard part. It puts the chosen payment method into the shipping package, so WooCommerce cannot serve a stale rate, and it recalculates the rate when the customer changes the payment method, on both the classic and the block checkout.
- **You write** nothing more when the fee is the merchant's [markup](#markup): declare `FEATURE_MARKUP` and the framework limits it to the chosen payment methods.

When the fee is your own, such as a tariff-dependent surcharge, add your own field in `get_method_form_fields()` and use `apply_fee_for_package()`, which returns the cost unchanged when the fee does not apply. Give the field a key of its own: `fee` belongs to `FEATURE_MARKUP`.

```php
<?php
use Woodev\Framework\Shipping\Shipping_Method_Courier;

final class My_Carrier_Express_Method extends Shipping_Method_Courier {

	/**
	 * Gets the instance fields the merchant edits in the shipping zone.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	protected function get_method_form_fields(): array {
		return [
			'handling_fee' => [
				'title'    => __( 'Handling fee', 'my-carrier' ),
				'type'     => 'text',
				'default'  => '',
				'desc_tip' => __( 'A fixed amount, or a percentage such as 5%.', 'my-carrier' ),
			],
		];
	}
}
```

Then, in `rate_package()`, after you know the carrier's price:

```php
<?php
$cost = $this->apply_fee_for_package( $cost, (string) $this->get_option( 'handling_fee', '' ), $cost, $package );
```

`apply_fee_for_package( float $cost, string $fee, float $base_for_percent, array $package )` reads `150` as an amount and `5%` as a percentage of `$base_for_percent`. If you only need the yes/no answer, call `fee_applies_for_package( $package )`. When no payment method has been chosen yet, a restricted fee does not apply.

### A price that always depends on the payment method

Some carriers put the payment method into the quote itself: a cash-on-delivery commission is part of the price. Such a method has no `fee_payments` setting that could switch the recalculation on, so declare it on the method **class**:

```php
<?php
use Woodev\Framework\Shipping\Shipping_Method_Courier;

final class My_Carrier_Cod_Method extends Shipping_Method_Courier {

	/**
	 * Tells the framework that the price always depends on the payment method.
	 *
	 * @return bool
	 */
	public static function declares_payment_dependent_price(): bool {
		return true;
	}
}
```

This is a static method, not a feature in `$this->supports`. WooCommerce collects a cart's packages before it builds the method objects, so an instance setting would be read too late. Every instance of the method then recalculates when the customer changes the payment method.

To offer only some payment gateways with a delivery method, which is a different thing, filter `woodev_shipping_available_payment_gateways`. It receives the available gateways, the chosen shipping method (or `null`) and the chosen pickup point (or `null`), and returns the gateways to offer. The framework removes one kind on its own, afterwards: [payment on receipt in another currency](#exporting-an-order-placed-in-another-currency).

## Delivery paid on receipt

A payment gateway can let the buyer pay online for the goods only, while the carrier collects the delivery price from the recipient. This works only with a carrier that can collect such a payment, so the carrier's method **class** declares it:

```php
<?php
use Woodev\Framework\Shipping\Shipping_Method_Pickup;

final class My_Carrier_Pickup_Method extends Shipping_Method_Pickup {

	/**
	 * Tells the framework that this carrier can collect the delivery price on receipt.
	 *
	 * @return bool
	 */
	public static function declares_delivery_on_receipt(): bool {
		return true;
	}

	/**
	 * Narrows the answer for one package.
	 *
	 * @param array $package WooCommerce shipping package.
	 * @return bool
	 */
	public function can_collect_delivery_on_receipt( array $package ): bool {
		return parent::can_collect_delivery_on_receipt( $package )
			&& 'BY' !== ( $package['destination']['country'] ?? '' );
	}
}
```

Like [`declares_payment_dependent_price()`](#a-price-that-always-depends-on-the-payment-method), the declaration is a static method, because it is read before the method objects exist. `can_collect_delivery_on_receipt()` is optional: override it when the carrier cannot collect for some destinations, contracts or tariffs.

The gateway side is a [gateway feature](../../payments/payment-gateways/#delivery-paid-on-receipt): the merchant switches the option on in the payment method's settings. The option appears there only while a method that declares the capability is registered.

The mode applies to a rate when all of this is true:

- the buyer has chosen a gateway that has the option switched on;
- `can_collect_delivery_on_receipt()` returns `true` for the package;
- the buyer pays in the shop currency;
- the goods in the cart cost more than zero.

The framework then sets the cost and the taxes of the rate to zero, so the order total is exactly what the buyer pays online, and keeps the real amount on the rate. A rate that is already free is left alone. When the mode does not apply, the delivery price stays in the order total and is paid online as usual.

### What is stored in the order

WooCommerce copies the amount from the rate to the order's shipping line. These meta keys are a stable contract:

| Where | Meta key | Value |
|---|---|---|
| Shipping line | `_woodev_delivery_on_receipt_amount` | What the recipient pays, tax included. A decimal string in the order currency. |
| Shipping line | `_woodev_delivery_on_receipt_tax` | The tax part of that amount. A decimal string, `0` without tax. |
| Shipping line | `_woodev_delivery_on_receipt_gateway` | The ID of the payment gateway the mode was applied for. |
| Order | `_woodev_delivery_on_receipt_total` | The sum over the shipping lines. |

The shipping line is the only source of the amount. The order meta is a copy for list queries: the framework rewrites it, or deletes it, every time the order is built at checkout. Do not read it when you export an order.

### Exporting the amount to the carrier

Read the amount with one call when you build the carrier's request:

```php
<?php
use Woodev\Framework\Shipping\Delivery_On_Receipt;

$due = Delivery_On_Receipt::due( $order );

if ( $due['amount'] > 0 ) {
	// The goods are prepaid. The recipient pays exactly $due['amount'], of which $due['tax'] is tax.
}
```

`due()` returns `amount`, `tax` and `lines`. Each element of `lines` holds the shipping line (`line`) and its own `amount`, `tax` and `gateway`. An order without the mode returns zeros and no lines.

If the amount is above zero but the shipment can no longer collect it, for example because the merchant changed the tariff after the order was placed, refuse the export and tell the merchant the amount and the reason. Never export such an order without the amount.

Your method's rate may differ in this mode, for example when the carrier requires a declared value. The framework adds `delivery_on_receipt` to the [rate cache](../methods-and-rates/) context of a method that declares the capability, so the two quotes never share a cache entry. Ask `Delivery_On_Receipt::applies( $this, $package )` in `rate_package()` when you need the answer.

### What the buyer sees at checkout

You write nothing for the classic checkout. While the mode applies to a package:

- the delivery row reads «Name: 350 ₽ при получении», because WooCommerce prints no price for a rate that costs zero. The framework adds it to the `woocommerce_cart_shipping_method_full_label` filter, from the amount on the rate;
- the order total is the goods only;
- the payment gateway shows its notice above its own fields, with `{сумма доставки}` replaced by the sum over the packages the mode applied to. On the pay-for-order page of such an order it is the order's own amount;
- a pickup point that takes no money (`accepts_cod` is `false`) cannot be chosen, and the buyer reads why. A point whose cash support is unknown stays open, and so does every point when there is nothing to collect (free delivery, or a delivery your carrier cannot collect). The server-side check at checkout goes through the same decision;
- on the pay-for-order page of an order that carries the amount, only the gateways with the switch on are offered. Otherwise a switch to cash on delivery would collect the goods with the delivery gone.

When the chosen delivery cannot collect, the mode does not apply: the delivery price is in the total and is paid online, with no notice. The block checkout is not covered yet.

### What the buyer and the merchant see afterwards

You write no code for this. Once an order carries the amount, the framework shows it wherever the delivery price would be read as 0:

- **The buyer.** A row «Доставка (оплата при получении): 350 ₽» follows the delivery row in the order emails, on the thank-you page and in «Мои заказы». The order total stays the goods alone.
- **The merchant.** The same row sits under the delivery total of the order editor, the «Заказы доставки» page shows «350 ₽ при получении» instead of «0 ₽», and the delivery analytics counts the amount in «paid by the buyer», so a delivery does not look loss-making.
- **Two order notes.** One when the order is placed (the recipient pays the amount; if the parcel is refused it is not received), and one when the tracked delivery status becomes `returning` or `returned` (the amount was not collected). Each is written once per order. Nothing is refunded, no status changes and no carrier is called.

## City limit

`FEATURE_CITY_LIMIT` makes a method available only in some cities, or everywhere except some. It needs the shared location layer, so the plugin must return `true` from `needs_location_provider()`. See [Location & checkout fields](../location-and-checkout-fields/).

- **The merchant sees** «Ограничение по городам» (City limit) with three choices: «Без ограничений» (No limit), «Доступен только в городах» (Available only in these cities) and «Недоступен в городах» (Not available in these cities), and a list of cities to search and pick, up to 200. If the shipping zone names regions, the search covers only those regions.
- **The framework does** the rest: it hides the method from a customer whose city the limit excludes.

```php
<?php
// In the constructor of your method, before parent::__construct():
$this->supports = [ self::FEATURE_CITY_LIMIT ];
```

The limit never hides shipping because of missing data:

- While the customer has not chosen a city, the method stays available.
- A saved city that the current location provider no longer recognises is ignored. A list of only such cities does not make the method vanish for everyone, and the settings form warns the merchant.
- If the location layer fails, the method stays available.

The same limit is added to WooCommerce's own «Самовывоз» (Local pickup) method on every store that runs a Woodev shipping plugin.

The limit is built and tested on the classic checkout. The block checkout reads the same saved city, but it is not covered by acceptance tests in this framework version (%%FRAMEWORK_VERSION%%), so test it there before you promise it to a merchant.

## Box packing

`FEATURE_BOX_PACKING` packs the cart into parcels before your rate is calculated. The merchant sees a packing mode, and `rate_package()` receives the packed parcels as its second argument. [Packaging & box packing](../packaging-and-box-packing/) covers the modes, the boxes and the result.

```php
<?php
// In the constructor of your method, before parent::__construct():
$this->supports = [ self::FEATURE_BOX_PACKING ];
```

## Shipping classes

`FEATURE_SHIPPING_CLASSES` limits a method to one WooCommerce shipping class, for example "bulky goods".

- **The merchant sees** a «Shipping class» field with "Any shipping class", "No shipping class" and every class of the store.
- **The framework does** the check: with a class selected, the method is offered only when every item in the cart that needs shipping has that class. One other item hides the method, and the reason goes to the log while «Логирование» (Logging) is on.

```php
<?php
// In the constructor of your method, before parent::__construct():
$this->supports = [ self::FEATURE_SHIPPING_CLASSES ];
```

## Additional services

An additional service is an extra the carrier sells with the delivery: an SMS notice, a fitting room, a signature on delivery. **Declaring the list is declaring the support**, so there is no feature constant. Override `declare_services()` and return `Carrier_Service` objects.

- **The merchant sees** «Дополнительные услуги» (Additional services), a multiselect of the services that can be picked. Services the carrier adds on its own are not shown.
- **The framework does** the bookkeeping. The services in the quote are saved with the rate on the order's shipping line, so the export sends the services the customer was quoted, whatever the settings say by then.

```php
<?php
use Woodev\Framework\Shipping\{Carrier_Service, Shipping_Method_Courier};

final class My_Carrier_Express_Method extends Shipping_Method_Courier {

	/**
	 * Declares the services the carrier offers.
	 *
	 * @return Carrier_Service[]
	 */
	protected function declare_services(): array {
		return [
			// A plain service the merchant can tick.
			new Carrier_Service( 'SMS', __( 'SMS notification', 'my-carrier' ) ),

			// A service with a value: the goods value of the order.
			new Carrier_Service( 'COD', __( 'Cash on delivery', 'my-carrier' ), 'sum', Carrier_Service::SOURCE_DECLARED_VALUE ),

			// An automatic service: never offered, added whenever its value is not null.
			new Carrier_Service( 'PARCELS', __( 'Number of parcels', 'my-carrier' ), 'count', Carrier_Service::SOURCE_CUSTOM, '', false ),
		];
	}
}
```

`Carrier_Service` takes a code, a name for the merchant, an optional parameter name, the source of the parameter's value, a one-line description and a `selectable` flag. You can also return arrays with the keys `code`, `name`, `parameter`, `parameter_source`, `description` and `selectable`. An entry that cannot be used is dropped rather than breaking the settings screen.

The parameter's source decides where its value comes from:

- `Carrier_Service::SOURCE_DECLARED_VALUE` is the goods value of the package or order lines, the same number insurance uses.
- `Carrier_Service::SOURCE_CUSTOM` is a value you compute by overriding `resolve_service_parameter()`:

```php
<?php
use Woodev\Framework\Shipping\{Carrier_Service, Shipping_Method_Courier};

final class My_Carrier_Express_Method extends Shipping_Method_Courier {

	/**
	 * Computes the value of a service parameter.
	 *
	 * @param Carrier_Service     $service The service.
	 * @param array<string,mixed> $subject What is priced or exported.
	 * @return int|float|string|null
	 */
	protected function resolve_service_parameter( Carrier_Service $service, array $subject ) {
		if ( 'PARCELS' === $service->get_code() ) {
			return $subject['packed'] instanceof \Woodev_Packer_Result ? $subject['packed']->get_package_count() : null;
		}

		return parent::resolve_service_parameter( $service, $subject );
	}
}
```

`$subject` holds `context` (`package` or `order`), `package`, `order`, `items`, `packed` and `declared_value`. Returning `null` leaves a selectable service out. An automatic service needs a parameter, because without one nothing could say when it applies.

Read the services with the same resolver on both ends:

```php
<?php
// While quoting, in rate_package():
$services = $this->resolve_services_for_package( $package, $packed );

// While exporting an order:
$services = $this->resolve_services_for_order( $order, $items, $packed );

// Each entry is [ 'code' => string, 'name' => string, 'parameter' => int|float|string|null ].
```

The filter `woodev_shipping_resolved_services` receives the resolved list, the method and the subject, and lets a site add or drop an entry.

:::caution
The framework adds the chosen services to the rate-cache key. If `resolve_service_parameter()` reads anything else, such as a plugin-wide setting, add that input to your `get_rate_cache_context()` too, or a change to it keeps serving the cached quote.
:::

A carrier can refuse a service for an account and fail the whole quote because of it. The fallback is yours: retry without the refused service, remember the refusal for a while, and tell the merchant. The framework does not guess which services your carrier accepts together.

## Show a field only when

Any entry of your `get_method_form_fields()` can carry a `show_if` rule. The field then appears only while the rule holds:

```php
<?php
use Woodev\Framework\Shipping\Shipping_Method_Courier;

final class My_Carrier_Express_Method extends Shipping_Method_Courier {

	/**
	 * Gets the instance fields the merchant edits in the shipping zone.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	protected function get_method_form_fields(): array {
		return [
			'pricing'    => [
				'title'   => __( 'Pricing', 'my-carrier' ),
				'type'    => 'select',
				'default' => 'tariff',
				'options' => [
					'tariff' => __( 'By carrier tariff', 'my-carrier' ),
					'fixed'  => __( 'Fixed cost', 'my-carrier' ),
				],
			],
			'fixed_cost' => [
				'title'   => __( 'Fixed cost', 'my-carrier' ),
				'type'    => 'price',
				'default' => '',
				'show_if' => [
					'setting'  => 'pricing',
					'operator' => '=',
					'value'    => 'fixed',
				],
			],
		];
	}
}
```

- `setting` is the **unprefixed** key of the controlling field, as you wrote it in `get_method_form_fields()`.
- `operator` is `=`, `!=`, `in` or `not_in`, and defaults to `=`. For `in` and `not_in`, `value` is a list.
- A checkbox compares as `yes` or `no`.
- Several rules go in a list, with an optional `relation` of `AND` (the default) or `OR`.
- The whole `show_if` can be a closure that returns the rule. It runs when the form is built.

The rule works on the method's own page and inside the WooCommerce window that edits a method in a zone. A rule that cannot be honoured, such as an unknown operator or a field that depends on itself, is dropped and the field stays visible: a broken rule never hides a setting the merchant needs. Hiding is presentation only. A hidden field is still submitted and keeps its saved value.

A `.wc-enhanced-select` or `.wc-product-search` field works in that window with no JavaScript of yours.

## Other filters and hooks

| Hook | Type | Arguments | Use it to |
|---|---|---|---|
| `woodev_shipping_method_{method_id}_form_fields` | filter | `$fields`, `$method` | Add, remove or change instance fields. |
| `woodev_shipping_method_{method_id}_supports_{feature}` | action | `$method`, `$feature` | React when a feature is declared. Dashes in the feature name become underscores. |
| `woodev_shipping_insurance_cod_gateways` | filter | `$gateways`, `$method` | Say which gateways count as payment on receipt, for insurance and the rate cache key. |
| `woodev_shipping_resolved_services` | filter | `$services`, `$method`, `$subject` | Change the resolved additional services. |
| `woodev_shipping_available_payment_gateways` | filter | `$gateways`, `$chosen_method`, `$pickup_point` | Offer only some payment gateways. |

Two more features, `FEATURE_COD` and `FEATURE_DECLARED_VALUE`, only record intent. `supports_cod()` and `supports_declared_value()` answer whether a method declared them, and the framework changes nothing because of the answer.

## Putting it together

This method declares every feature on the page. It is a second courier method for the plugin built in [Shipping plugin anatomy](../plugin-anatomy/): add it to `get_shipping_method_classes()` and load its file before the plugin is built.

`my-carrier/includes/shipping/class-my-carrier-express-method.php`

```php
<?php
defined( 'ABSPATH' ) || exit;

use Woodev\Framework\Shipping\{Carrier_Service, Shipping_Method_Courier, Shipping_Plugin, Shipping_Rate};

/**
 * Express courier delivery by My Carrier, with every optional feature switched on.
 */
final class My_Carrier_Express_Method extends Shipping_Method_Courier {

	/** The method id, stored in every shipping zone that uses the method. */
	const METHOD_ID = 'my_carrier_express';

	/**
	 * Sets up the method.
	 *
	 * @param int $instance_id The shipping zone instance id, or 0 when the method is not in a zone.
	 */
	public function __construct( $instance_id = 0 ) {
		$this->method_title       = __( 'My Carrier: express courier', 'my-carrier' );
		$this->method_description = __( 'Fast delivery to the customer\'s door.', 'my-carrier' );
		$this->supports           = [
			self::FEATURE_MARKUP,
			self::FEATURE_FREE_SHIPPING,
			self::FEATURE_ROUNDING,
			self::FEATURE_DELIVERY_TIME,
			self::FEATURE_COST_LIMITS,
			self::FEATURE_INSURANCE,
			self::FEATURE_FEE_PAYMENTS,
			self::FEATURE_CITY_LIMIT,
			self::FEATURE_BOX_PACKING,
			self::FEATURE_SHIPPING_CLASSES,
		];

		parent::__construct( $instance_id );
	}

	/**
	 * Gets the method id.
	 *
	 * @return string
	 */
	public static function get_method_id(): string {
		return self::METHOD_ID;
	}

	/**
	 * Gets the plugin that owns the method.
	 *
	 * @return Shipping_Plugin
	 */
	protected function get_plugin(): Shipping_Plugin {
		return My_Carrier_Plugin::instance();
	}

	/**
	 * Gets the instance fields the merchant edits in the shipping zone.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	protected function get_method_form_fields(): array {
		return [
			'pricing'    => [
				'title'   => __( 'Pricing', 'my-carrier' ),
				'type'    => 'select',
				'default' => 'tariff',
				'options' => [
					'tariff' => __( 'By carrier tariff', 'my-carrier' ),
					'fixed'  => __( 'Fixed cost', 'my-carrier' ),
				],
			],
			'fixed_cost' => [
				'title'   => __( 'Fixed cost', 'my-carrier' ),
				'type'    => 'price',
				'default' => '',
				'show_if' => [
					'setting'  => 'pricing',
					'operator' => '=',
					'value'    => 'fixed',
				],
			],
		];
	}

	/**
	 * Insures the shipment by default, because the carrier charges for it anyway.
	 *
	 * @return string
	 */
	protected function get_default_insurance_mode(): string {
		return self::INSURANCE_ALWAYS;
	}

	/**
	 * Declares the additional services the carrier offers.
	 *
	 * @return Carrier_Service[]
	 */
	protected function declare_services(): array {
		return [
			new Carrier_Service( 'SMS', __( 'SMS notification', 'my-carrier' ) ),
			new Carrier_Service( 'PARCELS', __( 'Number of parcels', 'my-carrier' ), 'count', Carrier_Service::SOURCE_CUSTOM, '', false ),
		];
	}

	/**
	 * Computes the value of a service parameter.
	 *
	 * @param Carrier_Service     $service The service.
	 * @param array<string,mixed> $subject What is priced or exported.
	 * @return int|float|string|null
	 */
	protected function resolve_service_parameter( Carrier_Service $service, array $subject ) {
		if ( 'PARCELS' === $service->get_code() ) {
			return $subject['packed'] instanceof \Woodev_Packer_Result ? $subject['packed']->get_package_count() : null;
		}

		return parent::resolve_service_parameter( $service, $subject );
	}

	/**
	 * Quotes one package.
	 *
	 * @param array<string,mixed>        $package The WooCommerce shipping package.
	 * @param \Woodev_Packer_Result|null $packed  The packed parcels, or null.
	 * @return Shipping_Rate|null
	 */
	protected function rate_package( array $package, ?\Woodev_Packer_Result $packed ): ?Shipping_Rate {
		$parcels   = null === $packed ? 1 : max( 1, $packed->get_package_count() );
		$insurance = $this->resolve_insurance_for_package( $package );
		$services  = $this->resolve_services_for_package( $package, $packed );

		if ( 'fixed' === $this->get_option( 'pricing', 'tariff' ) ) {
			$cost = (float) $this->get_option( 'fixed_cost', 0 );
		} else {
			$cost = 450.0 * $parcels;
		}

		if ( $insurance['enabled'] ) {
			$cost += $insurance['declared_value'] * 0.005;
		}

		$cost += 20.0 * count( $services );

		$rate = new Shipping_Rate( $this->id, $this->get_rate_id(), $this->get_title(), $cost );

		// The carrier's delivery period; the framework adds the merchant's extra days.
		return $rate->with_delivery_days( 2, 3 );
	}
}
```

A merchant who adds this method to a zone sees the pricing choice, the markup, free delivery, rounding, the delivery period, the cost limits, the insurance choice, the payment methods for the markup, the city limit, the packing mode, the shipping class and the services, all on one form. The markup, free delivery, rounding and the cost limits apply to the rate after your code returns it.

## Next steps

- [Methods & rates](../methods-and-rates/) explains `rate_package()`, the rate object and the rate cache.
- [Packaging & box packing](../packaging-and-box-packing/) explains the `$packed` argument.
- [Location & checkout fields](../location-and-checkout-fields/) covers the location layer that the city limit needs.
