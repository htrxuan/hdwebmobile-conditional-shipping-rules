# HDWebmobile Conditional Shipping Rules

Hide shipping methods or change their cost based on cart total, weight, categories, customer role, country and more.

- **WordPress.org:** https://wordpress.org/plugins/hdwebmobile-conditional-shipping-rules/
- **Requires:** WordPress 6.9+, WooCommerce, PHP 7.4+
- **License:** GPLv2 or later

## Description

WooCommerce shipping zones decide which methods exist for an address. HDWebmobile Conditional Shipping Rules decides which of those methods a customer actually sees, and what they cost, based on what is in the cart and who is buying.

A rule has conditions and an action. When every condition you set matches the cart, the action runs. Some examples:

* Hide free shipping when the cart weighs more than 20 kg
* Show only local pickup when the cart contains furniture
* Add 15% to express shipping for international orders
* Charge wholesale customers a fixed 5.00 for standard shipping
* Hide same-day delivery on Sundays

### Conditions
* Cart subtotal (minimum and/or maximum, after coupons)
* Total cart weight
* Number of items
* Product categories in the cart (contains any of / contains none of)
* Shipping classes in the cart (contains any of / contains none of)
* Coupons used in the cart (any of / none of)
* Customer role, including guests
* Shipping country
* Day of the week (your site's time zone)

### Actions
* Hide the chosen shipping methods
* Show only the chosen shipping methods
* Add a fixed amount to their cost
* Add a percentage to their cost
* Set their cost to a fixed amount
* Keep their cost between a minimum and maximum (free methods stay free)

You can target a single method in a single zone (for example "Europe — Flat rate") or every method of a type ("Any Free shipping method"). Rules run from top to bottom, and you can reorder, disable or edit them at any time. Shipping tax is recalculated when a cost changes.

Works with the block-based Cart and Checkout and with the classic shortcode checkout.

### Security by design
* Only users who can manage WooCommerce can change rules, and every change is protected by a nonce.
* Every value is validated on save: numbers are range-checked, and every category, shipping class, role, country and shipping method must exist on your site. Actions come from a fixed list; nothing you type is ever run as code.
* Rules are checked on the server against the cart WooCommerce built. Nothing the browser sends can change which rules apply.

## Limitations

* Rules adjust existing shipping methods; they do not create new ones. Set up your zones and methods under WooCommerce > Settings > Shipping first.
* If your rules hide every method for a cart, the customer sees WooCommerce's normal "no shipping options" message.
* Up to 100 rules.

## License

GPLv2 or later.
