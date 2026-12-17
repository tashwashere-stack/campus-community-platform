# Campus Community Platform (PHP + MySQL)

One account for two campus services:

- **CampusBites**: students sell homemade food to other students.
- **CivicFix**: students report campus problems (coming later).

Built so far: homepage, login / sign-up, admin sign-in with role-based access, **Seller Registration & Verification** (USER 1:1 SELLER_PROFILE; an admin approves or rejects, which grants or removes the `seller` role in HAS_ROLE), **Food browsing** (`/food`, for signed-in students and sellers; guests are sent to sign in) with filters and allergen-safe browsing, **Seller Menu Management & Daily Listings** (`/menu`, approved sellers only; what they publish appears on `/food`) and **CivicFix issue reporting** (`/civicfix`; admins can delete any issue).

**Stack**
- **Backend:** plain PHP 8 with no framework.
- **Database:** MySQL 8 or MariaDB 10.5+.
- **SQL:** 100% raw SQL through **PDO prepared statements** with `?` placeholders. No ORM and no query builder.
- **Passwords:** hashed with bcrypt (`password_hash` / `password_verify`).

---

## Folder layout

```
campus_platform_php/
├── public/                     <- the ONLY folder the web server serves
│   ├── index.php               front controller: loads routers, handles errors
│   └── static/style.css, app.js
├── shared/
│   ├── bootstrap.php           loads everything below
│   ├── config.php              reads config.local.php + environment overrides
│   ├── db.php                  PDO connection, transaction(), run()
│   ├── web.php                 render, flash, redirect, sessions, CSRF, e()
│   └── router.php              tiny URL router ({seller_id} placeholders)
├── templates/                  layout.php, forbidden.php, csrf_error.php, not_found.php
├── features/
│   ├── home/                   router.php, queries.php, index.php
│   ├── login/                  router.php, queries.php, auth.php, passwords.php,
│   │                           login.php, profile.php
│   ├── admin_auth/             router.php, queries.php, guards.php,
│   │                           admin_login.php, portal.php
│   ├── seller_registration/    router.php, queries.php, apply.php, review.php
│   ├── menu_management/        router.php, queries.php, photos.php, list.php, edit.php
│   ├── food_discovery/         router.php, queries.php, browse.php, detail.php
│   ├── civicfix/               router.php, queries.php, uploads.php, feed.php, new.php, detail.php
│   └── _future_feature_template/  router.php, queries.php (copy for a new feature)
├── db/
│   ├── schema.sql              every table + seed data (MySQL dialect)
│   ├── init_db.php             (re)builds the database from schema.sql
│   ├── migrate_menu_photos.php adds the menu_item_image table to an existing database (create-only)
│   └── seed_civicfix_demo.php  adds 5 demo CivicFix issues + photos (insert-only, idempotent)
├── tests/e2e_check.php         231 end-to-end checks on a throwaway database
├── config.example.php          copy to config.local.php (git-ignored)
└── var/                        sessions/ and uploads/civicfix/ (created automatically, 0700)
```

Each feature folder has the same three parts:
- `router.php`: the URLs.
- `queries.php`: one class holding that feature's raw SQL.
- Page templates: plain `.php` files that print every value through `e()`.

---

## How to run

### 1. Install PHP and MySQL (macOS / Homebrew)

```bash
brew install php mysql
```

```bash
brew services start mysql
```

MariaDB works too (`brew install mariadb`); this machine runs MariaDB 13.

### 2. Set up MySQL

Create the database and an app account that can only touch `campus_platform*` databases (the tests need the throwaway `campus_platform_e2e`). Replace `choose-a-password`:

```bash
mysql -u root -e "CREATE DATABASE campus_platform CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; CREATE USER 'campus_app'@'localhost' IDENTIFIED BY 'choose-a-password'; GRANT ALL PRIVILEGES ON \`campus\\_platform%\`.* TO 'campus_app'@'localhost';"
```

Then copy the config file and put that password in it:

```bash
cp config.example.php config.local.php && chmod 600 config.local.php
```

### 3. Build the tables and start the server

```bash
php db/init_db.php
```

```bash
php -d upload_max_filesize=5M -d post_max_size=26M -S 127.0.0.1:8080 -t public public/index.php
```

Open http://127.0.0.1:8080.

`init_db.php` **drops and recreates every table**, so it deletes all data. Run it only to get a clean demo database.

**Apache / Nginx:** point the document root at `public/` and send every request that is not a real file to `public/index.php`. Never serve the project folder itself, because `config.local.php` would become downloadable.

### Running the tests

```bash
php tests/e2e_check.php
```

The script creates a throwaway database `campus_platform_e2e`, loads `schema.sql`, starts two copies of the app (ports 8765 and 8766), runs **231 checks** over real HTTP, then stops the servers and drops the database. Your `campus_platform` data is never touched. It exits with code 1 if any check fails, or if the server logged a PHP warning.

| Group | Checks |
|---|---|
| Homepage, login, admin access, seller flow | 29 |
| CSRF: every POST without the token is refused | 16 |
| Sessions, cookies and headers | 17 |
| Input handling: injection, escaping, validation | 5 |
| Rate limiting | 10 |
| CivicFix: reports, photo uploads, feed filters, image route, admin-only delete | 48 |
| Seller menu: items, allergens, daily listings, ownership (IDOR), access, CSRF, validation | 47 |
| Browse food: sign-in required, users and sellers browse, filters, allergy hiding, menu → /food link-up | 18 |
| Dish photos: upload, limits, real-type check, ownership, serving, cleanup | 25 |
| Schema: RESTRICT rules and CHECK constraints | 16 |

### Settings

| Where | Setting | Meaning |
|---|---|---|
| `config.local.php` | `db_socket` / `db_host` / `db_port`, `db_name`, `db_user`, `db_password` | MySQL connection |
| `config.local.php` | `timezone` | PHP and MySQL `NOW()` use this zone (default `Asia/Dhaka`) |
| environment | `DEMO_MODE=1` | List the demo accounts on the sign-in pages. **Off by default**; never enable it on a real server. |
| environment | `HTTPS_ONLY=1` | Mark the session cookie `Secure` (set this when served over HTTPS) |
| environment | `CAMPUS_DB_NAME` | Use another database (the tests use this) |
| environment | `CAMPUS_SESSION_DIR` | Where session files go (default `var/sessions`) |
| environment | `CAMPUS_MENU_UPLOAD_DIR` | Where dish photos go (default `var/uploads/menu`; the tests use a temporary folder) |
| environment | `CAMPUS_UPLOAD_DIR` | Where CivicFix photos go (default `var/uploads/civicfix`; the tests use a temporary folder) |

### Demo accounts (from `schema.sql`)

| Email | Password | Roles |
|---|---|---|
| admin@campus.edu | admin123 | admin, student |
| student@campus.edu | student123 | student |
| rahim@campus.edu | seller123 | student (seller application **Pending**) |
| karim@campus.edu | seller123 | student, seller (application **Approved**) |

For a class demo, show these on the login page by starting the server like this:

```bash
DEMO_MODE=1 php -d upload_max_filesize=5M -d post_max_size=26M -S 127.0.0.1:8080 -t public public/index.php
```

### Demo script

1. Open `/` signed out: the intro, live counts and campus buildings.
2. Sign in as `rahim@campus.edu` and open **Seller application**: the status is Pending.
3. Log out, then go to `/admin/login` and sign in as `admin@campus.edu`: you land on the portal.
4. Under **Review sellers**, approve Rahim. The flash confirms the `seller` role was granted.
5. Sign in as Rahim again: the homepage now says "You are an approved seller".
6. Sign in as `student@campus.edu` and open `/admin`: you get **403 Not allowed**.

---

## SQL traceability

### Every file that contains SQL

| File | What its SQL does |
|---|---|
| `db/schema.sql` | Creates all 25 tables and inserts the seed data |
| `db/init_db.php` | Runs `schema.sql` statement by statement, then counts the tables |
| `features/login/queries.php` | Users, roles, sign-up, the login-attempt log |
| `features/admin_auth/queries.php` | The admin role check and the portal numbers |
| `features/home/queries.php` | Homepage counts and the buildings summary |
| `features/seller_registration/queries.php` | Seller applications and granting / removing the seller role |
| `features/menu_management/queries.php` | A seller's menu items (+ allergen tags in filters) and daily listings, every query scoped to the seller |
| `features/food_discovery/queries.php` | Open listings of approved sellers with combined filters, allergen tags, filter dropdowns, a user's allergies |
| `features/civicfix/queries.php` | Issue feed with filters, one issue, its photos, inserts into issue_report / issue_image, id lookups |
| `db/seed_civicfix_demo.php` | No SQL of its own: calls `CivicFixQueries` to insert the demo issues |
| `features/_future_feature_template/queries.php` | Example menu-item queries (not loaded) |
| `shared/db.php` | `SET time_zone = ?` once per connection |
| `tests/e2e_check.php` | Test setup and checks (throwaway database only) |

Router files never contain SQL. They call the `*Queries` classes inside `transaction()`.

### Tables each feature touches

| Feature | Reads | Writes |
|---|---|---|
| home | campus_area, pickup_point, seller_profile, food_category, issue_category | none |
| login | users, has_role, role, login_attempt | users, has_role, login_attempt |
| admin_auth | users, has_role, role, seller_profile, campus_area | login_attempt (through sign-in) |
| seller_registration | seller_profile, users, role | seller_profile, has_role |
| menu_management | seller_profile, menu_item, food_category, filters, allergen, daily_listing, pickup_point, campus_area, menu_item_image | menu_item, filters, daily_listing, menu_item_image |
| food_discovery | daily_listing, menu_item, food_category, seller_profile, users, pickup_point, campus_area, filters, allergen, has_allergy | has_allergy |
| civicfix | issue_report, issue_image, issue_category, campus_area, users | issue_report, issue_image (delete also cascades to assignment, status_history, resolution, issue_feedback) |

### Walkthrough: approving or rejecting a seller (one transaction)

`POST /admin/sellers/{seller_id}/approve` (`features/seller_registration/router.php`):

1. `check_csrf()` compares the form's token with the session's. A mismatch gives 403 and no SQL runs.
2. `require_admin()` runs `AdminQueries::userHasRole()`, an `EXISTS` query on HAS_ROLE + ROLE. A user who is not an admin gets 403.
3. `transaction()` runs `START TRANSACTION`, then:
   1. `lockApplication()`: `SELECT ... FROM seller_profile WHERE seller_id = ? FOR UPDATE`. The row stays locked, so a second admin clicking Reject at the same moment waits.
   2. If the row is missing, or already has that status, the function returns a message without changing anything.
   3. `setApprovalStatus()`: `UPDATE seller_profile SET approval_status = ? WHERE seller_id = ?`.
   4. To approve, `grantSellerRole()`: `INSERT INTO has_role ... SELECT ?, role_id FROM role WHERE role_name = 'seller' ON DUPLICATE KEY UPDATE ...`, which does nothing if the role is already there.
   5. To reject, `revokeSellerRole()`: `DELETE FROM has_role WHERE user_id = ? AND role_id = (SELECT role_id FROM role WHERE role_name = 'seller')`.
4. `COMMIT`. If any step throws, `transaction()` runs `ROLLBACK` instead, so the status and the role can never disagree.
5. The flash message is queued only after the commit, then a 303 redirect goes back to the review page.

### Every query, by file

**`features/login/queries.php` (`LoginQueries`)**
- `findUserWithRolesByEmail`: user + password hash + `GROUP_CONCAT` of role names, via LEFT JOINs.
- `findUserById`: the profile row, loaded on every request by `current_user()`.
- `getUserRoles`: role names via `has_role JOIN role`.
- `findExistingEmails`: `WHERE email IN (?, ?, ...)`, with one placeholder per email.
- `emailExists`: `SELECT 1 FROM users WHERE email = ?`.
- `createUser`: `INSERT INTO users ...`; the new id comes from `lastInsertId()`.
- `assignRole`: `INSERT ... SELECT` that looks the role up by name, with `ON DUPLICATE KEY UPDATE` as a no-op.
- `countRecentFailuresForEmail`: failures in the last N minutes since the last success (`NOW(6) - INTERVAL ? MINUTE`).
- `countRecentFailuresForIp`: failures from one IP in the last N minutes.
- `recordLoginAttempt`: `INSERT INTO login_attempt`.

**`features/admin_auth/queries.php` (`AdminQueries`)**
- `userHasRole`: `SELECT EXISTS (... has_role JOIN role ...)`.
- `getPortalCounts`: four scalar `COUNT(*)` sub-queries in one row.
- `countUsersPerRole`: `role LEFT JOIN has_role ... GROUP BY`.
- `listAdmins`: users with the `admin` role.

**`features/home/queries.php` (`HomeQueries`)**
- `getPlatformSummary`: six scalar counts.
- `getMySellerStatus`: the signed-in user's `approval_status`.
- `listBuildings`: `SUBSTRING_INDEX(area_name, ' / ', 1)` grouped, with a LEFT JOIN on `pickup_point`.

**`features/seller_registration/queries.php` (`SellerQueries`)**
- `getApplicationByUser`, `createApplication`, `resubmitRejectedApplication`: the applicant side.
- `listApplications`: JOIN on users, with pending applications first, oldest first.
- `countByStatus`: `GROUP BY approval_status`, returned as `FETCH_KEY_PAIR`.
- `lockApplication` (`FOR UPDATE`), `setApprovalStatus`, `grantSellerRole`, `revokeSellerRole`.

**`features/menu_management/queries.php` (`MenuQueries`)**
- `findApprovedSeller`: the user's `seller_profile`, only if `Approved`. Together with `require_role('seller')`, this guards every `/menu` route (403 otherwise).
- `listItems`: menu items + category + `GROUP_CONCAT` of allergen names (LEFT JOIN `filters`/`allergen`), with a `listing_count` sub-query. `findItem`: `WHERE item_id = ? AND seller_id = ?` plus its `filters` ids, and null for another seller's item, which gives a 404.
- `createItem` (`lastInsertId()`), `updateItem` and `deleteItem` (all `... AND seller_id = ?`), and `replaceItemAllergens` (DELETE then INSERT `filters`, inside `transaction()`).
- `countExistingAllergens`: `IN (?, ?, ?)` with one `?` per id, which validates every submitted allergen id.
- `countListingsForItem`: `daily_listing.item_id` is `ON DELETE CASCADE`, so the router refuses to delete an item that still has listings instead of silently deleting them.
- `listListings` (newest first, with `is_open`) and `findListing` (`JOIN menu_item ... AND mi.seller_id = ?`).
- `createListing`: `INSERT ... SELECT` that only produces a row when the item belongs to the seller and the pickup point exists. `updateListing` and `deleteListing` are scoped with `JOIN menu_item ... AND mi.seller_id = ?`. A delete blocked by `order_item`'s `ON DELETE RESTRICT` becomes a friendly message.
- `order_cutoff_time` is a `TIME`. A new listing needs a real date of today or later, and its cut-off moment (date + time) must still be ahead.

**Dish photos** (`features/menu_management/photos.php` + `menu_item_image`)
- **Adding photos:** sellers attach up to 3 photos per dish (`photos[]`) on the add and edit forms, and remove them one at a time on the edit page. The checks are the same as CivicFix's: every file is checked before any is written (`is_uploaded_file()`, 5 MB each, real type from `finfo_file()`: JPEG, PNG or WebP).
- **Storage:** files go to `var/uploads/menu/` (0700 folder, 0600 files) under random names. If the database save fails, the stored files are deleted again. Deleting a dish deletes its photo files after the commit.
- **Serving:** `GET /menu/photos/{id}` needs sign-in, like `/food`, and serves only for dishes of Approved sellers (or the seller's own). It checks the stored name pattern and `realpath()`, then sends `Content-Type`, `nosniff` and `Content-Length`.
- **Where they show:** `/food` cards show the dish's first photo, the dish page shows all of them, and My Menu shows a thumbnail per dish.
- **Existing databases:** run `php db/migrate_menu_photos.php` once to add the `menu_item_image` table without rebuilding anything.

**`features/civicfix/queries.php` (`CivicFixQueries`)**
- `listIssues`: the feed, newest first, joining category, area and reporter. Scalar sub-queries add the first photo's id (`MIN(image_id)`) and the photo count. Fixed `AND ... ?` lines add the status, category, area and "mine" (`user_id`) filters.
- `findIssue`, `listImageIds`, `findImage`: the detail page and the image route.
- `createIssue`: leaves `status` and `created_at` to the column defaults (`'Open'`, now). `createIssueWithStatus` is used only by the seed script.
- `deleteIssue`: locks the issue row (`SELECT ... FOR UPDATE`), reads its photo filenames, then runs one `DELETE FROM issue_report`. Every CivicFix child table uses `ON DELETE CASCADE`, so its photos, assignments, status history, resolution and feedback rows go with it. Returns the filenames (or null if there is no such issue).
- `addImage`: stores only the random filename. `listCategories`, `listAreas`, `categoryExists`, `areaExists`, and the `find...By...` / `issueTitleExists` lookups serve the form and the seed script.

**CivicFix photo uploads** (`features/civicfix/uploads.php` + router)
- **Limits:** 0–5 photos, 5 MB each. Every file is checked before any is written: upload error, `is_uploaded_file()`, size, and the real type from `finfo_file()` (JPEG, PNG or WebP only).
- **Storage:** files go outside `public/` in `var/uploads/civicfix/`, as `bin2hex(random_bytes(16))` + extension, with mode 0600. If the database insert fails, the moved files are deleted again.
- **Serving:** `GET /civicfix/images/{id}` streams a file only if its stored name matches `^[a-f0-9]{32}\.(jpg|png|webp)$` and `realpath()` stays inside the folder. It sends `Content-Type` from the extension, plus `nosniff` and `Content-Length`.
- **PHP limits:** PHP's default upload limit is 2 MB per file and 8 MB per form, hence the `-d upload_max_filesize=5M -d post_max_size=26M` flags in the run command. A form larger than 26 MB arrives empty and is refused as "Form expired".
- **Admin delete:** `POST /civicfix/{id}/delete` runs `check_csrf()`, then `require_admin()` (signed out: `/admin/login`; not an admin: 403, even for the reporter). Rows are deleted in one transaction, and the photo files are removed only after it commits. Admins see a Delete button, with a confirm prompt, on the issue page and on each feed row.
- **Statuses:** `issue_report.status` has no CHECK constraint, only `DEFAULT 'Open'`. The app uses the fixed list `Open`, `In Progress` and `Resolved` (`CivicFixQueries::STATUSES`).

---

## How sign-in and role-based access work

- **`/login`:** `Auth::authenticate()` checks the rate limits, then the bcrypt hash. On success, `login_session()` calls `session_regenerate_id(true)` and stores only `user_id` and `login_at`.
- **Where you land:** admins go to `/admin`; everyone else goes to `?next=` (if it's a safe same-site path) or `/`.
- **`/admin/login`:** the same password check, then a separate SQL role check. A correct password on a non-admin account gives 403, and **no session is started**.
- **Every request:** `current_user()` re-reads the user and their roles from MySQL. Removing someone's admin role takes effect on their next click, and a deleted account is signed out.
- **Guards:**
  - `require_login()` redirects to `/login?next=...`.
  - `require_admin()` redirects to `/admin/login?next=...` if nobody is signed in, or gives 403 if the user is not an admin.
  - `require_role('seller')` gives the same 403 for any other role.

## Sign-in protection

- **Passwords:** bcrypt with cost 12. Passwords over 72 bytes are refused. An unknown email is still checked against a dummy hash, so response time doesn't reveal which emails exist.
- **Rate limits (`login_attempt` table):**
  - 5 failures for one email in 15 minutes lock that email.
  - 20 failures from one IP lock that IP.
  - The check runs **before** bcrypt, and both sign-in pages share it.
  - Unknown emails lock the same way, so a lockout reveals nothing.
  - Trade-off: anyone can lock a real account for 15 minutes by typing 5 wrong passwords.
- **Sessions:**
  - PHP keeps session data **on the server** (`var/sessions`, mode 0700); the cookie holds only a random id.
  - `use_strict_mode` refuses made-up ids.
  - The cookie is `HttpOnly` and `SameSite=Lax`, plus `Secure` with `HTTPS_ONLY=1`.
  - A sign-in expires after 8 hours.
  - Logging out deletes the server-side session, so a copied cookie stops working while your other devices stay signed in.
- **Demo passwords:** hidden unless `DEMO_MODE=1`.
- **Headers:** `Content-Security-Policy` (no inline scripts), `X-Frame-Options: DENY`, `nosniff` and `Referrer-Policy`; `X-Powered-By` is removed.

## CSRF protection

Every session gets a random 256-bit `csrf_token`. `render()` prints it in a `<meta name="csrf-token">` tag, and every POST form carries it as a hidden field.

Every POST route calls `check_csrf()` first, which compares the two with `hash_equals()`. These routes are covered:
- `/login`, `/logout`, `/register`
- `/admin/login`
- `/seller/apply`
- `/admin/sellers/{id}/approve` and `/admin/sellers/{id}/reject`

A missing or wrong token gives 403 "Form expired", and no SQL runs.

## Database safety rules

- **Prepared statements only.** Every value is a `?` placeholder, and `ATTR_EMULATE_PREPARES = false` makes MySQL do the preparing. The only SQL built from pieces is the `IN (?, ?, ...)` list (placeholders only) and the fixed `WHERE` added in `listApplications`.
- **Transactions:** every write runs inside `transaction()`. Flash messages are shown only after the commit.
- **Order history is protected:** `ON DELETE RESTRICT` on food_order → users / seller_profile, order_item → food_order / daily_listing, and payment → food_order / payment_method.
- **CHECK constraints:**
  - `unit_price >= 0`, `available_quantity >= 0`, `quantity > 0` and `amount >= 0`
  - ratings must be between 1 and 5
  - status values must be one of a fixed list
- **Escaping:** all output goes through `e()` (`htmlspecialchars`), and the app connects with a limited MySQL account rather than root.

## Schema notes (MySQL)

- `USER` is a reserved word, so the table is `users`.
- Keys are `AUTO_INCREMENT`. Ids can skip numbers (for example, campus areas 117–130 are unused) because InnoDB reserves ids in batches for `INSERT ... SELECT`.
- The campus areas are generated in SQL:
  - `WITH RECURSIVE floors` counts floors 2–12.
  - `CROSS JOIN` with zones A–H and the two open areas gives every floor its spots.
  - Hand-written rows add the Cafeteria (Floor 6) and the Library (Floors 8 and 9).
  - The Annex Building has Ground Floor, Floor 1 and Floor 2, each with North and South sides.
  - That's 122 areas in total.
- `pickup_point.area_id` and `order_item.unit_price` come from the ER diagram.
- Total amount is a derived value, calculated in queries rather than stored.

## Adding the next feature

1. `cp -r features/_future_feature_template features/menu_management`
2. Rename `ExampleQueries` and the URLs, and write the SQL in `queries.php` with `?` placeholders and a comment above each query.
3. Add page templates next to the router. Set `$title` at the top, print every value with `e()`, and put the hidden `csrf_token` field in every POST form.
4. Add `require BASE_DIR . '/features/menu_management/router.php';` to `public/index.php`.
5. Add checks to `tests/e2e_check.php`.
