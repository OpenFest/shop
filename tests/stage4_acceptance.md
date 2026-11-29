# Stage 4 acceptance tests — v1.3.2

Run these tests in staging with the actual local JSON-RPC endpoint and low-value test items. Confirm terminal fiscal/tender records after each test.

## 1. Connection check

- Log in as cashier or admin.
- Click **Провери myPOS**.
- Confirm the app sends exactly one `ReadItems` request with JSON-RPC id `1` to the configured `http://HOST:8090/jsonrpc` endpoint.
- Confirm HTTP `Content-Type` is `application/json; charset=utf-8` and the request timeout is 180 seconds (matching the WordPress source).
- An empty `result` is considered success.
- Confirm no receipt is printed and no payment row/order/stock amount changes.
- With endpoint unavailable, the action reports a connection error without creating a payment attempt.

## 2. Cash receipt

- Create a desk sale with `cash` selected.
- Confirm `ReadItems` id `1` occurs before `PrintReceipt` id `2`, using separate JSON-RPC 2.0 POST requests.
- Confirm `PrintReceipt` uses `PAYMENT_CASH`, correct amount, VAT, department, item names, variant labels, quantities, SKU text, order number and thank-you line.
- On a matching `printResult=SUCCESS`, confirm one `payments` row is `approved`, provider is `mypos`, order is `paid`, physical stock is consumed once, and receipt/Z numbers are stored.

## 3. Card receipt

- Create a low-value desk sale with card selected.
- Confirm tender type is `PAYMENT_CARD`.
- Confirm the terminal approves and returns a structured JSON-RPC `result` with `printResult=SUCCESS`, matching `salesTotal`, `payments`, receipt number and Z number.
- The supplied successful-card fixture is a two-line order totalling EUR 55.00: `PAYMENT_CARD` amount 55, `salesTotal` 55, `receiptNumber` 274, `zNumber` 23, and `invoiceNumber` 0.
- Confirm the adapter accepts that shape and generates `MYPOS-Z23-R274`. `invoiceNumber=0` is valid because receipt number + Z number form the fiscal reference.
- Confirm order is paid and stock is consumed exactly once.
- Do not rely on a log of the outgoing request or a synthetic `printResult=SUCCESS`; the response must come from the endpoint.

## 4. Card decline

- Simulate/perform a declined card operation that returns JSON-RPC error code `-37022`.
- Confirm payment becomes `declined`, order remains pending, and a desk-sale temporary reservation is released.
- Confirm FIFO allocation is rerun after stock release.
- Confirm a new payment attempt uses a new idempotency key.

## 5. No paper

- In a controlled test, obtain `result.printResult=NO_PAPER` with matching sales total and tender totals and valid receipt/Z numbers.
- Confirm payment status is `approved`, order becomes `paid`, stock is consumed once, and `fiscal_print_result=NO_PAPER` is stored.
- Confirm the UI displays a strong warning to not retry the payment.
- Confirm no second `PrintReceipt` is sent automatically.

## 6. ReadItems failure

- Stop the endpoint or block it before payment.
- Confirm ReadItems fails and PrintReceipt is never sent.
- Confirm payment attempt is `failed`; desk temporary reservation is released.

## 7. PrintReceipt timeout / malformed response

- Simulate a timeout after the PrintReceipt request has been sent or return a malformed/mismatched response.
- Confirm payment becomes `unknown`, order remains pending, reservation remains held, and another attempt is blocked.
- Confirm only admin reconciliation can resolve it after checking the terminal.

## 8. Exact amount and tender verification

- Return a response where `salesTotal` differs by 0.01 EUR.
- Return a response where tender key is wrong (`PAYMENT_CASH` for card or vice versa).
- Return a response where tender sum is short/over the order total.
- Each must become `unknown`; the app must not mark paid or release stock.

## 9. Fiscal data and privacy

- Confirm receipt number, invoice number, Z number, receipt date and print result are visible in payment history.
- Confirm `qrCode`, card data, authentication headers and credentials are not stored in `payments.response_payload` or application logs.

## 10. Confirmed card-success regression fixture

- `tests/fixtures/private-adapter-fixture.json` contains the supplied successful card JSON-RPC result with `qrCode` redacted.
- `php tests/private-adapter-tests.php` validates the actual 55.00 EUR response against a two-item card order, checks tender and sales totals, receipt reference, and confirms `qrCode` is not stored in payment metadata.
- The fixture is a replay of the user's observed response, not a live terminal test.

## 11. Environment limitation during package preparation

This build environment has no PHP cURL extension and no PostgreSQL server/`pdo_pgsql`, so the live HTTP/DB integration cannot be executed here. PHP syntax and JavaScript syntax checks can be run, but the final integration acceptance tests must be performed against your staging endpoint/database.

## 12. WordPress plugin parity

- The plugin source posts to `http://HOST:8090/jsonrpc` with `Content-Type: application/json; charset=utf-8` and a 180-second timeout. Configure the actual host IP in `MYPOS_JSONRPC_URL`.
- The plugin's `gateway_request()` validates `jsonrpc='2.0'`, the matching request ID, JSON-RPC errors, and the presence of `result`, then returns `response_data['result']`.
- The operator has confirmed that the forced-success assignment was removed from the legacy WordPress checkout. Keep the real terminal result intact and never replace it with a hard-coded success value.
- The latest supplied log confirms a real card-success response: `printResult=SUCCESS`, `salesTotal=55`, `PAYMENT_CARD` amount `55`, `receiptNumber=274`, `zNumber=23`. The fixture is included in `tests/fixtures/private-adapter-fixture.json` with `qrCode` redacted.
