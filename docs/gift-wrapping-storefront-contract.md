# Gift wrapping: storefront integration contract

The admin only **reads** gift data. The storefront writes it at checkout. Apply the `GIFT WRAPPING` block of `sql/proposed_changes.sql` first (local DB first, then production by hand).

| Table | Column | Meaning |
|---|---|---|
| orders | `gift_wrap_requested` TINYINT(1) 0/1 | gift order flag (drives the Gift badge) |
| orders | `gift_wrap_items_count` INT | total units wrapped = SUM(order_items.gift_wrap_qty) |
| orders | `gift_wrap_fee` DECIMAL(12,2) | fee charged, computed by the storefront once at checkout; the admin never recomputes it |
| orders | `gift_message` VARCHAR(500) NULL | gift card text; separate from `customer_note` |
| order_items | `gift_wrap_qty` INT, 0..quantity | units of this line to wrap |

Rules for the storefront:
- Fee today: 1–2 wrapped units = A$1.99 total; each unit beyond 2 adds A$1.00 (3 -> 2.99, 4 -> 3.99). Keep it in one config so it can later move to an admin setting; always **store the result**, so changing the rule never alters old orders.
- `grand_total` must include the fee: `subtotal - discount_total + shipping_total + tax_total + gift_wrap_fee`. Keep `subtotal` as items only.
- Write all gift columns in the same transaction that creates the order and its items. Non-gift orders may omit them (defaults 0 / NULL).
- Never show `gift_message` on public pages, order-status/tracking pages or emails other than to the buyer; do not log it.
- Existing orders keep the defaults (not gift, fee 0).
