# 04 - Business rules (follow exactly)

Settings live in `config/pos.php`, read from `.env` (defaults shown):
`NEAR_EXPIRY_DAYS=30`, `NEAR_EXPIRY_DISCOUNT_PERCENT=10`. Both are placeholders until the owner confirms.

## Stock status (one value per inventory row, stored in `inventory.stock_status`)
Check in this order and use the first match:
0. `quantity_on_hand > 0` and batch `expiry_date` is before today -> EXPIRED (cannot be sold or restocked;
   the owner removes it with "Remove stock", saved as an ADJUSTMENT in inventory history)
1. `quantity_on_hand = 0` -> OUT OF STOCK
2. batch `expiry_date` is within NEAR_EXPIRY_DAYS from today (and not yet expired) -> NEAR EXPIRY
3. `quantity_on_hand <= reorder_level` -> LOW STOCK
4. otherwise -> OKAY
Refresh `stock_status` after every sale, void, restock and stock removal, and run a daily scheduled command at 06:00
(`Asia/Manila`) because near-expiry changes with time. Expired batches (`expiry_date < today`) are not sold.

## Choosing the batch to sell (FEFO)
For a product, sell from the batch with the earliest `expiry_date` that has stock and is not expired.
If one sale needs more than one batch, split it into several `sale_item` rows (one per batch).

## Pay Now (one `DB::transaction()`, all or nothing)
1. Validate cart: each product has enough stock in sellable batches; quantities are whole numbers > 0.
2. Calculate each line: `unit_price` from `product.unit_price`; `discount_percent` = NEAR_EXPIRY_DISCOUNT_PERCENT if the batch is
   NEAR EXPIRY, otherwise 0; `line_amount = quantity * unit_price * (1 - discount_percent/100)`.
3. Insert `sale`: `subtotal = sum(quantity * unit_price)`, `total_amount = sum(line_amount)`, `discount_percent = 0`
   (sale-level discount is not used), `sale_status = 'PAID'`, `user_id` = logged-in user,
   `cash_received` = cash from the cashier, `change_amount = cash_received - total_amount`.
4. Insert `sale_item` rows (copy `unit_price` so later price changes do not alter this sale).
5. For each batch sold: lower `inventory.quantity_on_hand`, refresh `stock_status`, insert `inventory_history`
   (`quantity_change` negative, type SALE), then sync alerts (see Alerts).
6. Insert `audit_log`: action SALE, module SALES, `sale_id`, `transaction_reference = 'S-0001'` style,
   `details = 'Items 2, total 558.00, cash 600.00, change 42.00'`.
7. Cash received must be >= total. Round money to 2 decimals. If any step fails, roll back everything and show an error.

## Void a recorded sale (OWNER only, one `DB::transaction()`)
- Only sales with `sale_status = 'PAID'`. A reason is required.
- Set `sale_status = 'CANCELLED'`, `void_reason` = the reason, `voided_at = now()`, `voided_by` = the owner's `user_id`. Return each `sale_item.quantity` to the same batch's `inventory.quantity_on_hand`,
  refresh `stock_status`, insert `inventory_history` (positive `quantity_change`, type VOID), then sync alerts.
- Insert `audit_log`: action VOID, module SALES, `sale_id`, `details = 'Refund 192.00. Reason: ...'` (cut at 255 characters). Do not delete the sale.

## Restock and price change (OWNER only)
- Restock: add quantity to a batch's `inventory.quantity_on_hand`; `inventory_history` type RESTOCK; refresh status;
  audit_log INVENTORY_UPDATE (module INVENTORY).
- Price change: update `product.unit_price` only; past sales keep their copied `unit_price`;
  audit_log INVENTORY_UPDATE with `details = 'Price Serum: 120.00 to 125.00'`.
- Selling price (unit price) may never be lower than the cost price (Add product, Edit product, Update price):
  "Selling price is lower than the cost price (₱80.00)." Equal is allowed.
- Product names are unique: upper/lower case and extra spaces are ignored ("Rose  serum" = "Rose Serum"); extra spaces are
  removed before saving. "A product with this name already exists."
- Batch numbers (Add product's first batch and Add batch) use the format `B-YYYY-MM` (B-2027-03), new per product.
- Add product: validate, insert `product`, first `product_batch`, and `inventory` row; audit_log INVENTORY_UPDATE.
- Add batch ("Add batch" on an Inventory row, or Edit product): a new `product_batch` of the SAME product with its `inventory` row,
  plus one `inventory_history` RESTOCK row for the quantity received; audit_log INVENTORY_UPDATE. The POS still shows one card
  per product and sells the earliest-expiring batch first (FEFO).
- Remove stock: reason Expired, Damaged or Other. Other needs a note (5 to 150 characters), saved in the audit details
  as `reason: Other (note)`.
- Delete row (trash on an Inventory row, after the pink confirm box): checked per batch. A batch can be deleted only if it has no
  `sale_item` and no `inventory_history` rows, OR its only history is the first RESTOCK row from Add batch with the stock untouched
  (a batch added by mistake); otherwise refuse with "This batch has sales or history and cannot be deleted." In one transaction
  delete that RESTOCK row (if any), the batch's `alert_notification` rows, then its `inventory` row, then the `product_batch`.
  Deleting the last batch of a product also deletes the product. audit_log INVENTORY_UPDATE (module INVENTORY).

## Dashboard insights (owner only, read only, InventoryService::insights)
- Window: the last 30 days including today. Sold = quantity of SOLD items in PAID sales (voided items and cancelled sales
  never count). Stock = quantity of the product's batches that are not expired.
- Reorder soon: days left = stock / (sold / 30). Listed when under 7 days, fewest first:
  "Vitamins: about 3 days left (2 in stock)" (days rounded down; "less than 1 day left" under one day). Out of stock is not listed
  (it is already in the alerts).
- Slow movers: stock (not expired) but nothing sold in the window: "Serum: 9 in stock, no sales in 30 days". Most stock first.
- Nothing sold at all in the window: show "Not enough sales yet to estimate" instead of these two lists.
- Top sellers this month: the top 3 products by pieces sold this month (SOLD items of PAID sales), the same calculation as the
  Sales Summary PDF's Top 5 (`ReportService::topProducts`): "1. Conditioner: 3 sold · ₱345.00". None: "No sales this month yet."

## Audit log
Write a row for: login (LOGIN, SALES), failed login of an EXISTING username (LOGIN, SALES, "Failed login (wrong password)" or
"(inactive account)", plus ". Locked out for 60 seconds after 5 failed tries" on the 5th; never the password; an unknown username
only goes to laravel.log because audit_log.user_id must be a real user), pay (SALE, SALES), void (VOID, SALES), restock, price change, add/edit/delete product
(INVENTORY_UPDATE, INVENTORY), every PDF download (EXPORT, module INVENTORY for the Inventory list, SALES for the others;
details like `Sales Summary PDF 2026-11-01 to 2026-11-29`, plus the filters in brackets). The audit log is read-only in the app.
Shown (page and PDF): time as `m/d/Y h:i A` (12-hour with AM/PM); LOGIN / LOGOUT rows show "Account" as the module.
This is display only: the stored module stays as written above.

## Login and security
- `username` + password, only `is_active = 1`. Wrong login shows one generic message. Limit to 5 tries per minute.
- Session timeout after inactivity (default 120 minutes; use 30 for production). Regenerate the session after login.
- No sign-up page. HTTPS only in production. `APP_DEBUG=false` in production.
- Every page for a logged-in user is sent with `Cache-Control: no-store, no-cache, must-revalidate, private`, so Back after
  Log out never shows an old page. An old login page refreshes its token itself (no "session expired" message).
- Senior / PWD ID number: at least 4 characters, only letters, numbers and dashes.
- Senior / PWD and near-expiry are never both given on the same piece: the higher discount wins. When the cashier picks
  Senior Citizen or PWD in the payment box, the POS order panel switches its discount lines: a near-expiry discount that
  Senior/PWD replaces is shown crossed out ("replaced by Senior/PWD") and not counted, then a "Senior / PWD discount" line.
  That item's row switches to its full price (Serum ₱120.00) with a small "Senior/PWD applies" note; picking None switches back.
  In both modes: rows = Subtotal − near-expiry counted, and rows − Senior/PWD = Total (CartService::summary() works out both).

## Alerts and notifications
- Alerts are tracked in `alert_notification` so each one is shown once and emailed once. `AlertService::sync(inventory)` runs right
  after every `stock_status` refresh:
  - status is LOW STOCK, OUT OF STOCK or NEAR EXPIRY: make sure ONE open row (`resolved_at IS NULL`) exists for that batch and type.
    If an open row of another type exists for the batch, set its `resolved_at = now()` first. Never create a duplicate open row.
  - status is OKAY: set `resolved_at = now()` on the batch's open rows.
- `/alerts` lists the open rows with product, batch, quantity, expiry. The Alerts button shows the count of open rows.
- Daily email at 08:00 (`Asia/Manila`) to active OWNER accounts: the open rows with `emailed_at IS NULL`. After sending,
  set `emailed_at = now()` on them. If there are none, send nothing. Not by SMS. If the email fails (Brevo and Gmail both),
  `emailed_at` stays empty and the next run tries again.

## Email delivery (all emails)
- Every email (password reset, daily alert) goes through the Brevo Transactional Email REST API first, with Gmail SMTP as
  the backup: if Brevo answers anything but 201 (400, 401, 429, 5xx) or times out after 10 seconds, the same email is sent by SMTP.
- `POS_MAIL_VIA=brevo` (default) or `smtp`. An empty `BREVO_API_KEY` means SMTP only. Sender: "Jean Rose POS" <`MAIL_FROM_ADDRESS`>
  (must be verified in Brevo). Brevo free plan: 300 emails per day. See `docs/api/brevo-integration.md`.

## Password recovery (FR-03)
- Email option (Brevo API, Gmail SMTP backup): Laravel's password broker with table `password_reset_tokens`; because the column is `password_hash`, save the new
  password with `$user->password_hash = Hash::make($password)`.
- SMS option (planned): 6-digit code stored hashed in `password_reset_tokens.token`, valid 10 minutes, max 5 tries, sent by Semaphore.
- Same response whether or not the account exists. Only active accounts. Each link or code works once.

## Periods (Sales Records and PDF reports)
- Quick buttons: Today (default), Yesterday, This week (Monday to today), This month (1st to today), Custom range (From and To).
  Dates are Asia/Manila. Custom range: both dates required, To not before From, no future dates, at most 366 days.
  The old `?date=YYYY-MM-DD` link still works (one day).
- Previous period (the cards say "vs yesterday" for Today, "vs day before" for a past day, "vs previous period" for longer periods): one day -> the day before; this week so far -> the same days of last week;
  this month so far -> the same days of last month, stopping at last month's last day (Mar 1-30 -> Feb 1-28);
  a full calendar month -> the full month before it (Oct 1-31 -> Sep 1-30); any other range -> the same number of days just before it.
  A period that includes today (Today, This week, This month, or a custom range ending today) only has the sales up to now,
  so the previous period stops at the same time of day on its last day (today until 12:58 PM vs yesterday until 12:58 PM;
  this week Mon to Wed 12:58 PM vs last Mon to last Wed 12:58 PM). When last month is shorter, its whole last day counts.
- Comparison colours on the Sales Records cards: Total sales and Paid transactions up = green, down = red;
  Cancelled and Refunded down = green, up = red; Discounts given always grey. More than 999% shows "▲ over 999%".
- Refunded (one meaning everywhere: Dashboard, Sales Records cards, End-of-day summary, PDFs) = money given back ON THE DAY OF
  THE VOID (`voided_at`), whatever day the sale was made: voided items (after their share of the Senior/PWD discount) + whole
  cancelled sales. Shown as "₱1,222.00 · items ₱1,030.00 · cancelled ₱192.00". With filters on, the Sales Records cards show
  the filtered totals with a "Filtered" tag. Previous 0 and now more than 0 = "New";
  both 0 = "—"; no change = "0%" in grey.
- Dashboard top cards use the same comparison (App\Support\Comparison, Period::previous()): Today's sales "vs yesterday"
  (same time of day), This month "vs last month" (same days), Voided today on the money refunded (down = green),
  Senior/PWD today always grey. Links: Today's sales -> Sales Records (Today); This month -> Sales Records (This month);
  Voided today -> Reports with "Today" and the Void Report selected (`/reports?period=today&report=voids`; that report also
  counts by the day of the void); Senior/PWD today -> Sales Records (Today + Discount "Senior and PWD").
- Sales Records with more than one day: a date heading per day with that day's paid count and subtotal (PAID only).
  The End-of-day summary only shows when one day is selected. Sales are listed newest first.

## PDF reports (barryvdh/laravel-dompdf)
- OWNER only (route group `can:owner`). Page `/reports`; quick Download PDF buttons on Sales Records (current period and filters),
  Inventory and Audit Log (current dates and filters). GET `/reports/{report}/pdf` with report = sales, summary, discounts, voids,
  inventory, audit. Every download writes one EXPORT row in audit_log (see Audit log above).
- Every page: shop name, report title and period at the top; footer "Generated on <m/d/Y h:i A> (Asia/Manila) by <username>"
  and "Page X of Y". Font DejaVu Sans so ₱ prints. A4; Sales Records, Void Report and Audit log are landscape.
  The PDF allows print and copy only (no editing). This stops casual edits; it is not a digital signature.
- Counting: only PAID sales and SOLD items are in totals. Voided sales and voided items are listed in grey but not counted.
  Discounts are shown by type: Senior (with ID number), PWD (with ID number), Near-expiry. A sale belongs to the day it was made.
- Sales Records: sales grouped per day with the day subtotal, then totals (paid, cancelled, gross, discounts by type, net).
  "Refunded (already not counted)" is an info line UNDER the total: voided items are already left out, nothing is subtracted again.
  It uses the Refunded meaning above (by the day of the void, items + cancelled).
- Sales Summary: page 1 = totals, top 5 products (quantity sold), discounts by type, refunds (voided items and voided sales,
  by the day of the void);
  then sales per day in compact rows (a full month fits on one page).
- Senior/PWD Discount Report: one row per discounted sale (date, receipt no, customer name, ID number, type, gross, discount, net);
  totals per type (PAID only).
- Void Report: one row per voided item or whole sale, by the DAY OF THE VOID (`voided_at`): date and time, receipt no, product,
  qty, amount (money given back), reason, voided by. A sale cancelled because all its items were voided shows as its item rows.
- Inventory list: product, batch, expiry, quantity, status (now); totals per status. No period ("As of <date time>").
- File names: `JeanRose_<Report>_<from>_to_<to>.pdf` (`SalesRecords`, `SalesSummary`, `SeniorPWD`, `Voids`, `AuditLog`)
  and `JeanRose_Inventory_<today>.pdf`. An empty report shows one row saying so, and totals of 0 / ₱0.00.
- Layout: discounts are always negative amounts (-₱30.00; none = ₱0.00). Small tables are never split over two pages, a heading
  stays with its table, a TOTAL row (or a day's last sale) never starts a page alone. Inventory shows "AS OF <date time>" instead of "PERIOD".

## Money and dates
Money is DECIMAL with 2 decimals, shown with the peso sign. Timezone `Asia/Manila`. Date shown as `m/d/Y`; date and time as `m/d/Y h:i A` (12-hour with AM/PM, e.g. on the receipt).
