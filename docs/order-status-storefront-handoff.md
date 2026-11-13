# Order status: values, labels and the storefront change needed

`orders.order_status` is shared with the storefront. The admin owns the vocabulary (`App\Support\OrderStatus`). The storefront code was **not** modified from this project.

| # | Database value | Admin label | Storefront shows today |
|---|---|---|---|
| 1 | `pending` | Order Placed | Order Placed |
| 2 | `confirmed` | Order Confirmed | Confirmed |
| 3 | `processing` | Processing | Processing |
| 4 | `ready_for_dispatch` * | Ready for Dispatch | falls back to "Ready For Dispatch", timeline shows "Order Placed" |
| 5 | `shipped` (legacy value kept) | Dispatched | Shipped |
| 6 | `in_transit` * | In Transit | falls back to "In Transit", timeline shows "Order Placed" |
| 7 | `arrived_at_hub` * | Arrived at Delivery Hub | falls back to "Arrived At Hub", timeline shows "Order Placed" |
| 8 | `out_for_delivery` * | Out for Delivery | falls back to "Out For Delivery", timeline shows "Order Placed" |
| 9 | `delivered` | Delivered | Delivered |
| – | `cancelled` / `returned` | Cancelled / Returned | unchanged |

\* needs the ALTER in `sql/proposed_changes.sql` ("ORDER STATUS PROGRESSION").

## Storefront changes required (file: `app/Support/OrderStatus.php`)

1. `STEPS` to the nine rows above, in that order, using the admin labels (so `shipped` => `Dispatched`, `confirmed` => `Order Confirmed`).
2. `ALL` to include the four new values.
3. `TRANSITIONS` forward-only, as in the admin (`next()` in the admin class); `cancelled` only before `shipped`, `returned` from `shipped` onward.
4. `badgeClass()`: `in_transit`, `arrived_at_hub`, `out_for_delivery` => `in-transit`; `ready_for_dispatch` => `processing`.
5. `timeline()` and its tests derive from `STEPS`, so they follow automatically; `OrderStatusTest` expectations listing five steps must be updated.
6. `CustomerReturns` (delivered only) and the cancel rules (`pending` only) are unaffected.

Do this before staff use the four new stages: until then the storefront maps unknown values to the first step in its progress bar.

Nothing here adds courier tracking; the stages are set manually by staff.
