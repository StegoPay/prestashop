# Crypto payments for PrestaShop (StegoPay)

Customers pay in crypto on a hosted checkout. The money goes straight to your own wallets: your StegoPay signer holds
the keys. Orders are marked paid only from signed webhooks, after the payment is read back through the API with your key.

Works with PrestaShop 8.0 and later. Run end to end on PrestaShop 9.2.2 with PHP 8.5 and MySQL 9.6 against
StegoPay's test mode: guest order in EUR, payment priced in USD, signed webhooks, order paid once.
PrestaShop 9.2.2 itself supports PHP 8.1 to 8.5.

## Install
1. Zip the `cryptopayments` folder (the zip must contain the folder itself) and upload it in
   **Modules > Module Manager > Upload a module**, or copy the folder to `modules/` and install it there.
2. **Configure**: paste your API keys. In the StegoPay dashboard set the webhook URL to the one shown at the top of
   the settings (`https://<your shop>/module/cryptopayments/webhook`, or
   `index.php?fc=module&module=cryptopayments&controller=webhook` without friendly URLs) and paste its signing
   secret. Test and live webhooks can share that URL.
3. Start with **Test mode** on. Place a test order, check it turns *Payment accepted*, then switch to live.
4. **Payment > Preferences**: make sure the module is allowed for your currencies, countries and carriers.

Customers see the payment method as **Cryptocurrency** (change it with *Title*), with a small, muted "Powered by
StegoPay" line under it that links to stegopay.com. The line is on by default; switch off *Powered by* in the module
settings to hide it. The module's technical name stays the neutral `cryptopayments`.

## What happens when
Placing the order creates it in **Awaiting crypto payment** (a state the module adds) and sends the customer to the
checkout. Coming back, the order confirmation page shows a **Pay now** button while the order is unpaid; it reopens the
same checkout while that is still open.

| StegoPay says | Order |
|---|---|
| payment seen, confirming | private note |
| paid | **Payment accepted**: an order payment with the payment id as its transaction id; the usual email goes out |
| paid after the 30-minute price window | Payment accepted, or **Crypto payment: check needed** if *Late payments* is off |
| paid for an order already paid (two checkouts, even for another total) | note to refund the extra one; state unchanged |
| paid, but the order total changed since | Check needed, with the difference in the note |
| paid for a cancelled order | Check needed |
| ended short | Check needed: ask for the rest or refund |
| expired, nothing paid | note; the order stays awaiting (cancel it when you like) |

Stock is taken when the order is placed, as PrestaShop does for every payment method; paying doesn't take it again.

Notes go in the order's private note in the back office, one dated line each. Errors go to **Advanced Parameters > Logs**.
Each payment is applied once, however often its webhook repeats.

## Currencies
Payments are priced in US dollars. Another shop currency is converted with the European Central Bank's daily rate
from frankfurter.dev, cached for an hour. The order itself stays in its own currency.

## Refunds
Not automatic: send them from your own wallet, then record them on the order (e.g. a partial refund or credit slip).

## Tests
`php tests/run.php`: the shared logic against a fake store and API, and the PrestaShop adapter against stand-ins for
PrestaShop's classes on an in-memory SQLite copy of the module's tables (39 tests).

## License
AFL-3.0, the licence PrestaShop uses for its own modules. See [LICENSE](LICENSE).
