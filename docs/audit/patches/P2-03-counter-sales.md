# P2-03: Counter sales and catalogue

Proposed in R0, not applied.

**Finding.** `PosController::createOrder` uses the product id as the seller id, writes a column that does not exist, omits required ones and trusts the price sent by the client. The catalogue filter uses `products.seller_id`; the column is `user_id`. The financial report sums `order_items.total`; the column is `total_price`. These endpoints are admin-only and fail when used.

**Change.** First ask whether shops use this screen (`mkulima_app/lib/pos/pos_screen.dart`). FAYDA is a point-of-sale product, so R2 may make it unnecessary.

- **If it is not used:** remove the routes, the controller and the screen.
- **If it is used:** move order creation out of `MarketplaceController` into `App\Domain\Commerce\PlaceOrder`, and call it from both. Prices come from the product row.

**Test.** A counter sale stores the seller and total from the database, reduces stock once, and ignores a price in the request.
