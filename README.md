# PK Apparel retail API

The REST API behind the PK Apparel retail shop (www.retail.pkapparel.com), served at `retail-api.pkapparel.com`: plain PHP 8.2+ (no framework) on MySQL.
It is a project of its own, with its own database. It shares nothing with the wholesale website or its API.

**Only the retail website talks to it.** The Next.js website (the `pkapparel-retail` repository) calls it from its server.
Every request except `/v1/health` needs the shared `X-Client-Key`. Account routes also need a customer login token, admin routes a staff login token; cart routes work for guests with their cart token. Browsers never call this API directly.

The plan, decisions and open questions are in `PLAN.md` in the website repository.

## Requirements

- **PHP 8.2+** with `pdo_mysql`, `mbstring` and `gd` (product photos); `exif` (turns photos upright) and `intl` (web addresses for names with accents) are recommended
- **MySQL 8+ or MariaDB 10.4+**, utf8mb4
- **Composer**
- **A web server** whose document root is `public/` (Apache with `public/.htaccess`, or LiteSpeed)
  - Never point the domain at the API folder itself. As a safety net, the folder's own `.htaccess` sends every request into `public/` and turns off folder listings, and `storage/.htaccess` refuses all access.
  - Create `.env` on the server itself. Don't upload the one from your computer, `storage/logs/*`, `public/uploads/*` (except its `.htaccess`) or `tests/`.
  - `public/uploads` and `storage/` must be writable by PHP.

## Set up locally

1. Install the dependencies: `composer install`
2. Copy `.env.example` to `.env` and fill it in (locally: `APP_ENV=local`, `APP_DEBUG=true`).
3. Create the database and its user, then run `php bin/migrate.php`.
4. Serve `public/`: `php -S 127.0.0.1:8090 -t public public/index.php`
5. Check that http://127.0.0.1:8090/v1/health reports `"status":"ok"`.

## Commands

| Task | Command |
|---|---|
| Apply new database migrations | `php bin/migrate.php` |
| Admin accounts | `php bin/create-staff.php` (see [Staff accounts](#staff-accounts)) |
| Scheduled work | `php bin/cron.php`, every 15 minutes from cron (see [Scheduled work](#scheduled-work-cron)) |
| Run the tests | `composer test`: unit tests, and integration tests against the database in `DB_*` (skipped when it cannot be reached). Needs `CLIENT_KEY` set. |

**On hosting without a terminal (cPanel):**
- **New migrations:** in phpMyAdmin, open the retail database and *Import* each new file from `database/migrations`, in number order. Then record each one on the *SQL* tab, so `bin/migrate.php` never applies it twice: `INSERT IGNORE INTO schema_migrations (version) VALUES ('0001_create_staff_and_tokens');` (the file name without `.sql`). `bin/migrate.php` creates that table the first time it runs; without it, create it by hand with the statement in `src/Core/Migrator.php`.
- **Other `php bin/…` commands** can run once from *Cron Jobs*: add a job for the next minute, wait for it, then delete it. Its output is emailed to the cron email address, so a password made that way must be changed straight after logging in.

## Staff accounts

Staff log in to the website's admin panel at `/admin`. Every account can use every part of the admin (owner decision 2026-12-01); there are no roles. Staff manage the accounts there (*Staff accounts*: add, rename, switch off, make a new password). The first account is made here:

```
php bin/create-staff.php --name="Your Name" --email=you@example.com
```

- A new account gets a generated password, printed once. Change it under *My account* after logging in.
- `--reset-password --email=…` gives an account a new password and logs it out everywhere.
- `--deactivate` / `--activate` switch an account off or on. A switched-off account is locked out immediately.
- `--list` shows all accounts.

## How it is built

- **Request flow:** `public/index.php` → `App\Core\App` → Router (`routes/api.php`) → middleware → controller.
  - Services are created by a small autowiring container (`App\Core\Container`).
  - Middleware: `RequireClientKey` checks the website's shared secret; `RequireStaff` and `RequireCustomer` check the logins; `IdentifyBuyer` finds the customer or the guest's cart (cart and checkout).
- **Responses:**
  - success: `{"data": …, "meta": …}`
  - errors: `{"error": {"code", "message", "fields"}}`. Unexpected errors are logged with a reference and never show their details unless `APP_DEBUG=true`.
  - Input is checked with `App\Core\Validator`.
- **Units:** money in whole paisa (rupees × 100), times in UTC.
- **Logins** are random tokens. Only their SHA-256 hash is stored (`auth_tokens`). Login is rate-limited per visitor and per account (`rate_limits`). Staff sessions last 7 days; switching an account off or giving it a new password ends its sessions at once.
- **Settings** (`settings`, one JSON value per group): `company` (name, legal name, address, city, post code), `contact` (phone, WhatsApp, email), `delivery` (the charge, and the amount from which it is free) and `newsletter` (emails an hour), edited in the admin with `GET /v1/admin/settings` and `PUT /v1/admin/settings/{group}`. `GET /v1/site` gives the website the company, contact and delivery details. MySQL returns the keys of a JSON value in its own order, so read them by name.
- **The catalog** (migration `0003_create_catalog`):
  - **Departments and categories** (`departments`, `categories`) start as the wholesale shop's (Men, Women; Jeans pants … Polo shirts) and are kept by staff (Admin → Categories). A slug is made from the name once and never changes: it is part of the shop's addresses (`/men`, `/men/jeans-pants`). A department cannot take one of the website's own addresses (`Department::RESERVED`). One with products cannot be deleted, nor the last one.
  - **A category's kind** (`categories.kind`, one of `App\Models\ProductTypes::KINDS`) gives its products their details (fit, neckline, fabric…; rise and inseam are not asked for, owner decision 2026-12-13; stretch and fabric weight are a fixed choice, `ProductTypes::CHOICES`: light, medium or heavy, which the shop shows with the season it suits) and size systems (waist 24–48, letter XXS–5XL, or the product's own list).
  - **A department's own sizes** (`departments.size_system`, migration `0009_department_sizes`, owner decision 2026-12-13): Boys use length sizes, the garment's length in inches, 14, 16 … 38, whatever the category. They come first for its products (`ProductTypes::systemsFor`); its category's sizes stay possible. A department cannot drop them while products rely on them, and a category's kind can change whatever sizes such products use.
  - **Products** have one price for every colour and size (owner decision 2026-12-01), in paisa: what the customer pays. A product is in the shop (`active`) only with a shown colour that has a photo, and a product in the shop keeps one; otherwise it is a `draft`, or `archived` (out of the shop). A new one can be created straight into the shop. Its slug is made from its name when it is created and then stays, so links keep working after a rename.
  - **One page, one request** (owner decision 2026-12-13): `POST /v1/admin/products` and `PUT /v1/admin/products/{id}` take the product with `colors`, its whole list of colours in shop order (`App\Services\ProductVariations`): `[{id?, name, hex?, is_active?, images: [{path, alt}], pieces?: {size: number}}]`. Colours with an id change, those without are added, the product's others are deleted (only without stock). `pieces` change the stock with `stock_reason` (`received`, the default and always for a new product, `counted` or `damaged`) and `stock_note`. Everything is checked first, problems come back together per colour (`colors.1.name`, `colors.0.pieces.32`…), and all is saved in one transaction. `pieces` is not the `stock` the API shows, so sending back a product as it was read never changes its stock. Without `colors`, the colours stay as they are; `product-colors` and its `stock` endpoint still change one colour at a time.
  - **The shop shows** products that are `active`, with the colours that are switched on and have a photo (`Product::VISIBLE`).
- **Stock** (owner decisions 2026-12-01: one stock, online sales only, no barcodes yet):
  - Each colour has a row per size of its product (`variants`), with its pieces in stock. New colours and sizes start with none.
  - Only `App\Services\Stock` changes it, in a transaction that locks the rows, and every change is kept in `stock_movements` with who made it, why and a note: `received` (pieces added), `counted` (the stock set after counting; the difference is recorded) or `damaged` (pieces taken out). Orders add `sold` (placed), `cancelled` and `undelivered` (put back) and `returned` (returned pieces received), each with its order.
  - A size, colour or product with stock cannot be removed: its stock must be set to 0 first. A colour can be switched off instead, a product archived.
  - Product pages only see whether a size is in stock; the cart says how many are left when someone asks for more than that.
- **Customer accounts** (owner decisions 2026-12-02: email and password; ordering without an account is allowed too):
  - Signup, login, logout, email confirmation and password reset by single-use emailed links (`customer_tokens`, stored hashed), name, email, password and an address book of delivery addresses in Pakistan (name, mobile number, house and street, area, city, optional 5-digit postal code).
  - A new account works at once; the confirmation link makes sure order emails reach the customer. A reset link also confirms the address and ends the account's other sessions.
  - Logins are random tokens in `auth_tokens` (`user_type` customer, 30 days) and rate-limited like staff logins. Signup has a hidden trap field for bots and is limited to 5 accounts per visitor per hour.
- **Cart** (`/v1/cart`, `App\Services\CartService`): one line per colour and size, for a customer or a guest. A guest's first item starts a cart whose token comes back once in `meta.cart_token`; the website keeps it in a cookie and sends it as `X-Cart-Token`. At signup and login the guest cart joins the account's (the same colour and size add up, to at most the stock).
  - Always priced from the catalog. A line holds at most the pieces in stock (the answer says how many are left when more are asked for).
  - Each line has a state: `ok`, `reduced` (fewer left than it holds), `sold_out` or `unavailable` (no longer in the shop). The subtotal counts the lines that can be ordered, and `can_checkout` is true only when every line can.
- **Orders** (owner decisions 2026-12-02: cash on delivery only, no confirmation call, no tax; guests can order and give an email address; customers' emails go to their account's address):
  - `POST /v1/checkout` (`App\Services\OrderService`) places the cart as an order in one transaction, with the cart's stock locked: every line must still be orderable as it is (otherwise 409 `cart_changed` and nothing changes), the order keeps copies of the lines and of the address, the pieces leave the stock (movements "sold" with the order), and the cart is emptied. At most 10 orders per visitor per hour.
  - Totals: the lines, plus the delivery charge (the `delivery` setting, Rs 150 to start, changed under Admin → Company & delivery). No tax.
  - Order numbers look like `PK-261202-4821` (the date in Pakistan and four random digits).
  - A guest's order page is opened with the key from its emailed links (`GET /v1/orders/{orderNo}?key=…`, 128 random bits). The key is stored as it is, because every later email about the order repeats the link. When a customer confirms an email address (or resets their password through it), the guest orders placed with that address join their account.
- **Order handling** (`App\Services\OrderWorkflow`; owner decisions 2026-12-02: any courier):
  - Steps: `placed` → `packed` → `shipped` (staff type the courier and, optionally, the tracking number) → `delivered` (the courier collected the cash). An order can also go from `placed` straight to `shipped`.
  - `undelivered`: a shipped parcel the courier brought back. `cancelled`: by staff until the order ships, with an optional reason shown to the customer; by the customer from the order's page until it is packed. Both put the order's pieces back in stock.
  - Staff move an order with `POST /v1/admin/orders/{id}/steps {step, courier?, tracking_no?, reason?}`. A step that does not follow the order's status answers 409 `wrong_step`.
  - Every step goes into the order's history (`order_events`) with who took it (a staff member, the customer or the shop). Staff add notes to it with `POST /v1/admin/orders/{id}/notes`; the customer never sees them.
  - Customers cancel with `POST /v1/orders/{orderNo}/cancel {key}` (guests) or `POST /v1/account/orders/{orderNo}/cancel`.
- **Returns** (`App\Services\Returns`; owner decision 2026-12-02: 7 days, refunds by JazzCash or Easypaisa):
  - Pieces of a delivered order can be returned until 7 days after delivery (Pakistan dates; `return_deadline` and `returns_open` on the order). The customer chooses the pieces, gives a reason and the JazzCash or Easypaisa mobile number and name to refund (`POST /v1/orders/{orderNo}/returns` with the key, or `/v1/account/orders/{orderNo}/returns`). Each item says how many pieces can still be returned (`returnable`).
  - Staff answer with `POST /v1/admin/returns/{id}/{action}`: `approve` (with a note telling the customer how to send the pieces back) or `reject` (with the reason), then `receive` (the pieces go back in stock), then `refund` (staff send the money themselves, then record the amount and the transaction ID). A rejected return frees its pieces for another request.
  - The refund starts from the returned pieces' value (`items_paisa`); staff can change it (e.g. to refund the delivery charge too).
  - Staff see the queue with `GET /v1/admin/returns?status=`.
- **Customers for staff:** `GET /v1/admin/customers?q=` (accounts, newest first, with their orders and their value, cancelled ones left out). `PUT /v1/admin/customers/{id} {status: blocked|active}`: a blocked account is logged out everywhere and cannot log in; its orders stay.
- **Reports** (`GET /v1/admin/reports?days=7|30|90`, `App\Services\Reports`): for orders placed in the period (Pakistan dates): orders, pieces, value and average (cancelled ones left out), discounts given, delivered orders and the cash collected, cancelled and undelivered orders, refunds sent; orders per day, the 10 best sellers, the 10 cities with the most orders, the sizes with 2 pieces or fewer, and the sold-out sizes most customers wait for.
- **Marketing** (owner decisions 2026-12-02, question 22: all at launch):
  - **Sale prices:** a product's `sale_price_paisa`, below its price, is what customers pay while it is set; staff set and clear it (there are no scheduled sale dates). Cards and product pages give `price_paisa` (what is paid) and `was_paisa` (the regular price while on sale); cart lines too.
  - **Discount codes** (`discount_codes`, `App\Services\Discounts`; Admin → Discount codes): a percentage (1–90) or an amount off, or free delivery; optionally a minimum, first and last days (Pakistan dates), a total number of orders and once per email address. Unless staff allow it, a code does not apply to pieces already on sale. Customers type it in the cart (`PUT/DELETE /v1/cart/discount`, 20 tries an hour per visitor); the cart shows what it takes off, or why it does not apply (and checkout waits). Placing the order checks it again with its row locked, so a limited code cannot be used more often than allowed. Uses are counted from orders that were not cancelled. Discounts are in whole rupees; each line keeps its share (`order_items.discount_paisa`), so a refund starts from what was paid for the returned pieces.
  - **Free delivery above an amount** (`delivery.free_over_paisa`; owner decision 2026-12-02: counted after the discount code). The cart says how much more is needed (`free_delivery_missing_paisa`).
  - **Reviews** (`reviews`, `review_images`, `App\Services\Reviews`; owner decision 2026-12-02: buyers only, shown at once): one per product per delivered order, from the order's page (`POST /v1/orders/{orderNo}/reviews` with the key, or `/v1/account/orders/{orderNo}/reviews`; multipart: product, rating 1–5, title, body, photo1–photo3). The author shows as "Ali R.". The shop is emailed about each one; staff hide or show them (`GET /v1/admin/reviews`, `PUT /v1/admin/reviews/{id}`). Product pages give the average rating and the 20 newest shown reviews; cards the average.
  - **Wishlists** (`wishlist_items`; owner decision 2026-12-02: accounts only): `GET /v1/account/wishlist` (cards and slugs), `GET /v1/account/wishlist/slugs`, `PUT/DELETE /v1/account/wishlist/{slug}`, at most 200 products.
  - **Back-in-stock alerts** (`stock_alerts`, `App\Services\StockAlerts`): `POST /v1/stock-alerts {product, color, size, email}` for a sold-out size (20 an hour per visitor). The cron job emails each request once when the size is in stock again.
  - **Newsletter** (`newsletter_subscribers`, `newsletters`, `newsletter_deliveries`, `App\Services\NewsletterService`; owner decision 2026-12-02: written and sent from the admin): `POST /v1/newsletter {email}` sends a confirmation link (5 sign-ups an hour per visitor; nothing is sent to an address already subscribed), `POST /v1/newsletter/confirm` and `/unsubscribe {token}`. Staff write a draft, send themselves a test, then send it (`/v1/admin/newsletters`): a delivery per subscribed address, sent by the cron job in batches. Each newsletter has an unsubscribe link and the List-Unsubscribe headers mail apps use for their own button (one click posts to the website, which tells the API).
  - **Banners** (`banners`; Admin → Banners): `GET /v1/banners` gives the ones switched on, in their order; images are uploaded to `uploads/banners/`. A link is a page of the shop (`/men`) or an `https://` address.
- **Endpoints for the shop:** `GET /v1/shop/sections` (departments with the categories that have products), `GET /v1/products?department=&category=&q=&limit=` (cards, newest first, at most 500), `GET /v1/products/{slug}` and `GET /v1/banners`. Admin endpoints are under `/v1/admin/` (`catalog`, `products`, `product-colors`, `departments`, `categories`, `size-charts`, `uploads`, `discount-codes`, `reviews`, `newsletters`, `banners`…).
- **Database changes** are numbered SQL files in `database/migrations`.
  - Never edit one that has been applied anywhere; add a new one.
  - SQL must work on both MySQL 8 and MariaDB 10.4.

| Folder | What it contains |
|---|---|
| `public/` | `index.php` (the only entry point), `.htaccess` and `uploads/` (product photos) |
| `src/` | `Core/`, `Controllers/` (`Admin/` for the admin panel), `Middleware/`, `Models/`, `Services/` |
| `routes/api.php` | every route |
| `config/app.php` | settings, read from `.env` |
| `database/migrations/` | numbered SQL files |
| `bin/` | command-line scripts |
| `tests/` | PHPUnit tests |
| `storage/` | logs and cache; must be writable and must not be web-accessible |

## Scheduled work (cron)

`php bin/cron.php` runs every 15 minutes. It:

- sends the emails that wait for it: back-in-stock alerts first, then newsletter batches. Together they stay within the hourly budget set under Admin → Newsletter (100 to start), spread over the hour. Keep that budget well below the hosting's own hourly email limit, which also counts the order emails;
- once a day (Pakistan date), deletes guest carts untouched for 30 days, expired logins, email links that expired over 30 days ago, rate-limit counters older than a day, newsletter sign-ups not confirmed in 30 days, and old back-in-stock requests (sent 90 days ago, or waiting for a year). It records when it ran (`daily_job.last_run_at` in `settings`).

Running it twice does no harm. On cPanel, add it under *Cron Jobs*, every 15 minutes:

```
*/15 * * * * php /home/<account>/<api folder>/bin/cron.php
```

## Product photos

- Staff upload them in the admin. Each is checked to be a real image (at most 10 MB and 50 megapixels), re-encoded (which removes hidden data and photo metadata), turned upright and scaled to at most 2400 px (`App\Services\ImageStore`). Photos are saved as JPEG, images with transparency as PNG.
- They are stored in `public/uploads/products/{year}/{month}/`, and the database keeps their path, e.g. `uploads/products/2026/12/blue-jeans-3fa2c1.jpg`. Banners go to `uploads/banners/` and customers' review photos to `uploads/reviews/`, handled the same way.
- `public/uploads/.htaccess` stops anything in that folder from running as code. The website serves the photos on its own domain by passing `/uploads/*` on to this API.

## Configuration (`.env`)

`.env` holds secrets, so it is never committed. The template is `.env.example`.

- **`APP_ENV`, `APP_DEBUG`:** set `APP_DEBUG=false` in production. `APP_BASE_PATH` is only needed when the API lives in a sub-folder.
- **`CLIENT_KEY`:** a long random secret that the website sends with every request. It must equal `API_CLIENT_KEY` in the website's settings. Make one with `php -r "echo bin2hex(random_bytes(32));"`
- **`DB_*`:** the connection to the retail database.
- **`WEB_URL`:** the retail website, for the links in emails (locally: `http://localhost:3000`).
- **`MAIL_*`:** email (see below).

## Email

- **In development,** use `MAIL_DRIVER=log`: emails are written to `storage/logs/mail-YYYY-MM-DD.log` instead of being sent. The tests always do this.
- **On the hosting,** the shop's emails come from **retail@pkapparel.com**, the shop's own mailbox (owner decision 2026-12-06; order@pkapparel.com before). Create that mailbox in cPanel (*Email Accounts*), then set `MAIL_DRIVER=smtp`, `MAIL_HOST` and `MAIL_PORT` from cPanel → Email Accounts → Connect Devices (Secure SSL/TLS settings: usually `mail.pkapparel.com`, port 465, `MAIL_ENCRYPTION=ssl`), `MAIL_USERNAME=retail@pkapparel.com` and the mailbox password in `MAIL_PASSWORD`. Shared hosting usually blocks outside mail servers such as Gmail's.
- Until `MAIL_HOST`, `MAIL_USERNAME` and `MAIL_PASSWORD` are all filled in, emails go to the mail log and a warning is logged. A failed send is logged in `storage/logs/api-<date>.log` ("Email could not be sent").
- **Emails:** confirm your email address (after signup and after a change of address) and reset your password. For each order, to the customer, each with a link to the order's page: its summary when placed, shipped (courier and tracking number), delivered (until when pieces can be returned), cancelled, return request received, return approved (with staff's note) or rejected (with the reason), and refund sent. To the shop's contact email (Admin → Company & delivery), each with a link to the order in the admin: a new order, an order cancelled by the customer and a return request; and a notice for each new review.
- **Marketing emails:** the newsletter's confirmation link, the newsletters themselves (with an unsubscribe link and List-Unsubscribe headers) and back-in-stock alerts. These go out from the cron job within the hourly budget; all others go out at once.
- The text version of each email keeps the addresses of its web links ("View your order (https://…)").
- The footer of every email shows the shop's phone and email from Admin → Company & delivery. They start as the wholesale website's number (+92 3 000-911-000, WhatsApp 923000911000) and retail@pkapparel.com (owner decisions 2026-12-02 and 2026-12-06).
