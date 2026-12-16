-- =====================================================================
-- Campus Community Platform (CampusBites + CivicFix) — MySQL schema
-- =====================================================================
-- Runs on MySQL 8.0.16+ and MariaDB 10.5+ (both enforce CHECK constraints).
--
-- Run with:   php db/init_db.php
--        or:  mysql campus_platform < db/schema.sql
--
-- WARNING: the DROP statements below delete all existing data. This file
-- is meant to (re)build a clean demo database.
--
-- Notes
--   * All tables use InnoDB (needed for foreign keys and transactions) and
--     utf8mb4 (full Unicode, including Bangla text and emoji).
--   * USER is a keyword in MySQL, so the USER entity is the table "users".
--   * Keys use AUTO_INCREMENT. After an INSERT, the PHP code reads the new id
--     with PDO::lastInsertId() (MySQL has no INSERT ... RETURNING).
--   * Times are DATETIME. The app sets each connection's time_zone to the
--     app's zone, so NOW() and stored times agree.
--   * Every table from the relational schema is created now, so the next
--     features only need new queries, not new tables.
-- =====================================================================

SET NAMES utf8mb4;

-- Dropping tables that reference each other: switch FK checks off for
-- the drop only, then back on.
SET FOREIGN_KEY_CHECKS = 0;
DROP TABLE IF EXISTS
    issue_feedback, resolution, status_history, assignment, issue_image,
    issue_report, issue_category,
    seller_review, payment, payment_method, order_item, food_order,
    daily_listing, pickup_point, campus_area,
    menu_item_image, filters, menu_item, food_category, seller_profile,
    has_allergy, allergen, login_attempt, has_role, role, users;
SET FOREIGN_KEY_CHECKS = 1;

-- ---------------------------------------------------------------------
-- 1. Shared platform: users and roles  (USER  M:N  ROLE via HAS_ROLE)
-- ---------------------------------------------------------------------
CREATE TABLE users (
    user_id     INT AUTO_INCREMENT PRIMARY KEY,
    full_name   VARCHAR(100) NOT NULL,
    email       VARCHAR(255) NOT NULL UNIQUE,      -- login name, stored lower-case
    phone       VARCHAR(20),
    password    VARCHAR(255) NOT NULL,             -- bcrypt HASH, never plain text
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE role (
    role_id    INT AUTO_INCREMENT PRIMARY KEY,
    role_name  VARCHAR(30) NOT NULL UNIQUE          -- student, seller, admin, field_officer
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Junction table for the M:N relationship. The composite primary key
-- stops the same role being given to the same user twice.
CREATE TABLE has_role (
    user_id  INT NOT NULL,
    role_id  INT NOT NULL,
    PRIMARY KEY (user_id, role_id),
    FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE,
    FOREIGN KEY (role_id) REFERENCES role(role_id)  ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Security table (not an entity in the ER diagram; it supports sign-in)
-- ---------------------------------------------------------------------
-- Every sign-in attempt, used to slow down password guessing.
-- email is NOT a foreign key: attempts on unknown emails are logged too, so
-- the limit behaves the same whether or not an account exists.
-- DATETIME(6) keeps microseconds, so attempts in the same second stay ordered.
CREATE TABLE login_attempt (
    attempt_id    BIGINT AUTO_INCREMENT PRIMARY KEY,
    email         VARCHAR(255) NOT NULL,
    ip_address    VARCHAR(45)  NOT NULL,               -- 45 chars fits any IPv6 address
    attempted_at  DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    succeeded     BOOLEAN      NOT NULL,
    -- Indexes so "failures for this email / IP in the last 15 minutes" stays fast.
    INDEX login_attempt_email_time (email, attempted_at),
    INDEX login_attempt_ip_time    (ip_address, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE allergen (
    allergen_id    INT AUTO_INCREMENT PRIMARY KEY,
    allergen_name  VARCHAR(50) NOT NULL UNIQUE,
    description    TEXT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE has_allergy (
    user_id      INT NOT NULL,
    allergen_id  INT NOT NULL,
    PRIMARY KEY (user_id, allergen_id),
    FOREIGN KEY (user_id)     REFERENCES users(user_id)        ON DELETE CASCADE,
    FOREIGN KEY (allergen_id) REFERENCES allergen(allergen_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE campus_area (
    area_id      INT AUTO_INCREMENT PRIMARY KEY,
    area_name    VARCHAR(100) NOT NULL UNIQUE,
    description  TEXT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 2. CampusBites
-- ---------------------------------------------------------------------

-- USER  1:1  SELLER_PROFILE (REGISTERS_AS).
-- UNIQUE(user_id) is what enforces "one seller profile per user" in the
-- database itself, even if two requests arrive at the same moment.
CREATE TABLE seller_profile (
    seller_id        INT AUTO_INCREMENT PRIMARY KEY,
    user_id          INT NOT NULL UNIQUE,
    applied_at       DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    approval_status  VARCHAR(20) NOT NULL DEFAULT 'Pending',
    description      TEXT        NOT NULL,
    CONSTRAINT seller_profile_status_check
        CHECK (approval_status IN ('Pending', 'Approved', 'Rejected')),
    FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE food_category (
    category_id    INT AUTO_INCREMENT PRIMARY KEY,
    category_name  VARCHAR(50) NOT NULL UNIQUE,
    description    TEXT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE menu_item (
    item_id      INT AUTO_INCREMENT PRIMARY KEY,
    seller_id    INT NOT NULL,
    category_id  INT NOT NULL,
    item_name    VARCHAR(100) NOT NULL,
    description  TEXT,
    FOREIGN KEY (seller_id)   REFERENCES seller_profile(seller_id) ON DELETE CASCADE,
    FOREIGN KEY (category_id) REFERENCES food_category(category_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- MENU_ITEM  M:N  ALLERGEN
CREATE TABLE filters (
    item_id      INT NOT NULL,
    allergen_id  INT NOT NULL,
    PRIMARY KEY (item_id, allergen_id),
    FOREIGN KEY (item_id)     REFERENCES menu_item(item_id)    ON DELETE CASCADE,
    FOREIGN KEY (allergen_id) REFERENCES allergen(allergen_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- MENU_ITEM 1:N photos. Only a random filename is stored; the files live
-- outside public/ in var/uploads/menu/ and are served by GET /menu/photos/{id}.
CREATE TABLE menu_item_image (
    image_id     INT AUTO_INCREMENT PRIMARY KEY,
    item_id      INT NOT NULL,
    image_path   VARCHAR(255) NOT NULL,
    uploaded_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (item_id) REFERENCES menu_item(item_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- CAMPUS_AREA  1:N  PICKUP_POINT. The ER diagram's CONTAINS relationship
-- needs area_id here (it is not drawn in the relational diagram).
CREATE TABLE pickup_point (
    pickup_id      INT AUTO_INCREMENT PRIMARY KEY,
    area_id        INT NOT NULL,
    location_name  VARCHAR(100) NOT NULL,
    description    TEXT,
    FOREIGN KEY (area_id) REFERENCES campus_area(area_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE daily_listing (
    listing_id          INT AUTO_INCREMENT PRIMARY KEY,
    item_id             INT NOT NULL,
    pickup_id           INT NOT NULL,
    listing_date        DATE NOT NULL,
    unit_price          DECIMAL(10, 2) NOT NULL,
    available_quantity  INT NOT NULL,
    order_cutoff_time   TIME NOT NULL,
    CONSTRAINT daily_listing_unit_price_check         CHECK (unit_price >= 0),
    CONSTRAINT daily_listing_available_quantity_check CHECK (available_quantity >= 0),
    FOREIGN KEY (item_id)   REFERENCES menu_item(item_id) ON DELETE CASCADE,
    FOREIGN KEY (pickup_id) REFERENCES pickup_point(pickup_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- Order history is protected: ON DELETE RESTRICT on food_order,
-- order_item and payment means the database REFUSES to delete a user, a
-- seller profile, a listing or an order that still has order / payment
-- history pointing at it, instead of silently cascading that history away.
-- (Without this, deleting a user would cascade: users -> seller_profile ->
-- menu_item -> daily_listing, wiping past sales.)
-- ---------------------------------------------------------------------

-- Total_Amount is a DERIVED attribute (SUM of quantity * unit_price over
-- order_item), so it is calculated in queries, not stored.
CREATE TABLE food_order (
    order_id      INT AUTO_INCREMENT PRIMARY KEY,
    user_id       INT NOT NULL,
    seller_id     INT NOT NULL,
    order_date    DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    order_status  VARCHAR(20) NOT NULL DEFAULT 'Placed',
    CONSTRAINT food_order_status_check
        CHECK (order_status IN ('Placed', 'Ready', 'Picked Up', 'Cancelled')),
    FOREIGN KEY (user_id)   REFERENCES users(user_id)             ON DELETE RESTRICT,
    FOREIGN KEY (seller_id) REFERENCES seller_profile(seller_id)  ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- unit_price = price at the moment of ordering (shown on Order_Item in the ER diagram).
CREATE TABLE order_item (
    order_item_id  INT AUTO_INCREMENT PRIMARY KEY,
    order_id       INT NOT NULL,
    listing_id     INT NOT NULL,
    quantity       INT NOT NULL,
    unit_price     DECIMAL(10, 2) NOT NULL,
    CONSTRAINT order_item_quantity_check   CHECK (quantity > 0),
    CONSTRAINT order_item_unit_price_check CHECK (unit_price >= 0),
    FOREIGN KEY (order_id)   REFERENCES food_order(order_id)       ON DELETE RESTRICT,
    FOREIGN KEY (listing_id) REFERENCES daily_listing(listing_id)  ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE payment_method (
    method_id    INT AUTO_INCREMENT PRIMARY KEY,
    method_name  VARCHAR(50) NOT NULL UNIQUE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- FOOD_ORDER  1:1  PAYMENT  (UNIQUE order_id)
CREATE TABLE payment (
    payment_id             INT AUTO_INCREMENT PRIMARY KEY,
    order_id               INT NOT NULL UNIQUE,
    method_id              INT NOT NULL,
    amount                 DECIMAL(10, 2) NOT NULL,
    payment_status         VARCHAR(20) NOT NULL DEFAULT 'Pending',
    paid_at                DATETIME,
    transaction_reference  VARCHAR(100),
    CONSTRAINT payment_amount_check CHECK (amount >= 0),
    CONSTRAINT payment_status_check
        CHECK (payment_status IN ('Pending', 'Paid', 'Failed', 'Refunded')),
    FOREIGN KEY (order_id)  REFERENCES food_order(order_id)      ON DELETE RESTRICT,
    FOREIGN KEY (method_id) REFERENCES payment_method(method_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- FOOD_ORDER  1:1  SELLER_REVIEW  (UNIQUE order_id)
CREATE TABLE seller_review (
    review_id   INT AUTO_INCREMENT PRIMARY KEY,
    order_id    INT NOT NULL UNIQUE,
    rating      INT NOT NULL,
    comment     TEXT,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT seller_review_rating_check CHECK (rating BETWEEN 1 AND 5),
    FOREIGN KEY (order_id) REFERENCES food_order(order_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 3. CivicFix
-- ---------------------------------------------------------------------
CREATE TABLE issue_category (
    category_id    INT AUTO_INCREMENT PRIMARY KEY,
    category_name  VARCHAR(50) NOT NULL UNIQUE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE issue_report (
    issue_id     INT AUTO_INCREMENT PRIMARY KEY,
    user_id      INT NOT NULL,
    area_id      INT NOT NULL,
    category_id  INT NOT NULL,
    title        VARCHAR(150) NOT NULL,
    description  TEXT,
    status       VARCHAR(20) NOT NULL DEFAULT 'Open',
    created_at   DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id)     REFERENCES users(user_id),
    FOREIGN KEY (area_id)     REFERENCES campus_area(area_id),
    FOREIGN KEY (category_id) REFERENCES issue_category(category_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE issue_image (
    image_id     INT AUTO_INCREMENT PRIMARY KEY,
    issue_id     INT NOT NULL,
    image_path   VARCHAR(255) NOT NULL,
    uploaded_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (issue_id) REFERENCES issue_report(issue_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE assignment (
    assignment_id        INT AUTO_INCREMENT PRIMARY KEY,
    issue_id             INT NOT NULL,
    assigned_by_user_id  INT NOT NULL,
    assigned_to_user_id  INT NOT NULL,
    assigned_at          DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    assignment_status    VARCHAR(20) NOT NULL DEFAULT 'Assigned',
    FOREIGN KEY (issue_id)            REFERENCES issue_report(issue_id) ON DELETE CASCADE,
    FOREIGN KEY (assigned_by_user_id) REFERENCES users(user_id),
    FOREIGN KEY (assigned_to_user_id) REFERENCES users(user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE status_history (
    history_id          INT AUTO_INCREMENT PRIMARY KEY,
    issue_id            INT NOT NULL,
    changed_by_user_id  INT NOT NULL,
    old_status          VARCHAR(20),
    new_status          VARCHAR(20) NOT NULL,
    note                TEXT,
    changed_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (issue_id)           REFERENCES issue_report(issue_id) ON DELETE CASCADE,
    FOREIGN KEY (changed_by_user_id) REFERENCES users(user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE resolution (
    resolution_id           INT AUTO_INCREMENT PRIMARY KEY,
    issue_id                INT NOT NULL,
    prepared_by_user_id     INT NOT NULL,
    resolution_date         DATE NOT NULL DEFAULT (CURRENT_DATE),
    resolution_description  TEXT NOT NULL,
    FOREIGN KEY (issue_id)            REFERENCES issue_report(issue_id) ON DELETE CASCADE,
    FOREIGN KEY (prepared_by_user_id) REFERENCES users(user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE issue_feedback (
    feedback_id  INT AUTO_INCREMENT PRIMARY KEY,
    issue_id     INT NOT NULL,
    user_id      INT NOT NULL,
    rating       INT NOT NULL,
    comment      TEXT,
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT issue_feedback_rating_check CHECK (rating BETWEEN 1 AND 5),
    FOREIGN KEY (issue_id) REFERENCES issue_report(issue_id) ON DELETE CASCADE,
    FOREIGN KEY (user_id)  REFERENCES users(user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================================
-- Seed data
-- =====================================================================

-- The four platform roles.
INSERT INTO role (role_name) VALUES
    ('student'), ('seller'), ('admin'), ('field_officer');

-- Demo users. Passwords are bcrypt hashes of:
--   admin@campus.edu    -> admin123
--   student@campus.edu  -> student123
--   rahim@campus.edu    -> seller123   (has a PENDING seller application)
--   karim@campus.edu    -> seller123   (already an APPROVED seller)
INSERT INTO users (full_name, email, phone, password) VALUES
    ('Campus Admin',  'admin@campus.edu',   '01700000001', '$2b$12$1iszxSMT1jAaOgUpybIEtehLPhXO4DwnxrXFnKzmBOxryPdI6HiYS'),
    ('Nadia Student', 'student@campus.edu', '01700000002', '$2b$12$n7bJ2GJ4pUM/It9i/3Ri1eVouorJKhh8gOnwPMpvA.0bZgI.BVd0S'),
    ('Rahim Uddin',   'rahim@campus.edu',   '01700000003', '$2b$12$OeQBFqjp45/an7lCs5PyyuYN6lzp0348KIbl/FqaFp/tyF1N1alYm'),
    ('Karim Hossain', 'karim@campus.edu',   '01700000004', '$2b$12$OeQBFqjp45/an7lCs5PyyuYN6lzp0348KIbl/FqaFp/tyF1N1alYm');

-- Give roles by NAME (looked up with a JOIN) instead of hard-coding IDs.
-- The derived table v is built with UNION ALL, which works the same on
-- MySQL and MariaDB.
INSERT INTO has_role (user_id, role_id)
SELECT u.user_id, r.role_id
FROM (
          SELECT 'admin@campus.edu'   AS email, 'admin'   AS role_name
    UNION ALL SELECT 'admin@campus.edu',   'student'
    UNION ALL SELECT 'student@campus.edu', 'student'
    UNION ALL SELECT 'rahim@campus.edu',   'student'
    UNION ALL SELECT 'karim@campus.edu',   'student'
    UNION ALL SELECT 'karim@campus.edu',   'seller'
) AS v
JOIN users u ON u.email     = v.email
JOIN role  r ON r.role_name = v.role_name;

-- Seller applications: one pending, one approved.
INSERT INTO seller_profile (user_id, approval_status, description, applied_at)
SELECT user_id, 'Pending',
       'Homemade chicken biryani and khichuri, cooked fresh every morning.',
       NOW() - INTERVAL 1 DAY
FROM users WHERE email = 'rahim@campus.edu';

INSERT INTO seller_profile (user_id, approval_status, description, applied_at)
SELECT user_id, 'Approved',
       'Snacks and cha: singara, samosa, puri and milk tea.',
       NOW() - INTERVAL 10 DAY
FROM users WHERE email = 'karim@campus.edu';

-- ---------------------------------------------------------------------
-- Campus areas
-- ---------------------------------------------------------------------
-- CAMPUS_AREA keeps the ER diagram's columns (area_id, area_name,
-- description). The building / floor / spot is written into area_name as
--     "<Building> / <Floor> / <Spot>"   e.g. "Main Building / Floor 5 / Zone C"
-- so one area is precise enough to locate a pickup point or an issue.
--
-- Rows are inserted in walking order (building, then floor, then spot), so
-- ORDER BY area_id lists them naturally (Floor 2 before Floor 10).
-- InnoDB reserves AUTO_INCREMENT ids in batches for INSERT ... SELECT, so
-- there can be unused ids between the groups (e.g. 117-130). That is normal:
-- ids carry no meaning, only their order does.
-- ---------------------------------------------------------------------

-- Main Building: Basement, Ground Floor and the Auditorium.
INSERT INTO campus_area (area_name, description) VALUES
    ('Main Building / Basement',     'Main Building basement'),
    ('Main Building / Ground Floor', 'Main Building ground floor and entrance'),
    ('Main Building / Auditorium',   'Main Building auditorium');

-- Main Building, Floors 2-12. For every floor:
--   * Zones A-H     (classrooms)
--   * Open Area 1-2 (each floor has two open areas)
--   * plus the Cafeteria on Floor 6 and the Library on Floors 8 and 9.
-- MySQL has no generate_series, so a RECURSIVE CTE counts the floors:
-- it starts at 2 and keeps adding 1 while f < 12. CROSS JOIN then pairs
-- every floor with every zone, so 11 floors x 8 zones = 88 zone rows come
-- from one SELECT instead of 88 typed-out lines.
INSERT INTO campus_area (area_name, description)
SELECT CONCAT('Main Building / Floor ', spot.floor, ' / ', spot.name),
       spot.description
FROM (
    WITH RECURSIVE floors (f) AS (
        SELECT 2
        UNION ALL
        SELECT f + 1 FROM floors WHERE f < 12
    ),
    zones (n, zone) AS (
                  SELECT 1, 'A' UNION ALL SELECT 2, 'B' UNION ALL SELECT 3, 'C'
        UNION ALL SELECT 4, 'D' UNION ALL SELECT 5, 'E' UNION ALL SELECT 6, 'F'
        UNION ALL SELECT 7, 'G' UNION ALL SELECT 8, 'H'
    )
    -- Zones A-H on every floor
    SELECT floors.f AS floor, 1 AS kind, zones.n AS n,
           CONCAT('Zone ', zones.zone) AS name,
           CONCAT('Floor ', floors.f, ', Zone ', zones.zone, ': classrooms') AS description
    FROM floors CROSS JOIN zones

    UNION ALL

    -- Two open areas on every floor
    SELECT floors.f, 2, o.n, CONCAT('Open Area ', o.n),
           CONCAT('Floor ', floors.f, ', open area ', o.n)
    FROM floors CROSS JOIN (SELECT 1 AS n UNION ALL SELECT 2) AS o

    UNION ALL

    -- Facilities on specific floors
              SELECT 6, 3, 1, 'Cafeteria', 'Floor 6 cafeteria'
    UNION ALL SELECT 8, 3, 1, 'Library',   'Library, Floor 8 (first of two library floors)'
    UNION ALL SELECT 9, 3, 1, 'Library',   'Library, Floor 9 (second of two library floors)'
) AS spot
ORDER BY spot.floor, spot.kind, spot.n;

-- Annex Building: Ground Floor plus 2 floors, each split into North and South.
INSERT INTO campus_area (area_name, description)
SELECT CONCAT('Annex Building / ', fl.name, ' / ', side.name, ' Side'),
       CONCAT('Annex Building, ', fl.name, ', ', side.name, ' side')
FROM (SELECT 0 AS n, 'Ground Floor' AS name UNION ALL SELECT 1, 'Floor 1' UNION ALL SELECT 2, 'Floor 2') AS fl
CROSS JOIN (SELECT 1 AS n, 'North' AS name UNION ALL SELECT 2, 'South') AS side
ORDER BY fl.n, side.n;

-- Food pickup points, each placed in one campus area (CONTAINS 1:N).
INSERT INTO pickup_point (area_id, location_name, description)
SELECT a.area_id, v.location_name, v.description
FROM (
          SELECT 'Main Building / Floor 6 / Cafeteria' AS area_name, 'Cafeteria Counter' AS location_name, 'Pickup counter beside the cafeteria entrance' AS description
    UNION ALL SELECT 'Main Building / Ground Floor',               'Main Lobby Desk',      'Ground-floor lobby, next to the reception'
    UNION ALL SELECT 'Annex Building / Ground Floor / North Side', 'Annex North Entrance', 'Inside the Annex north entrance'
) AS v
JOIN campus_area a ON a.area_name = v.area_name;

INSERT INTO food_category (category_name, description) VALUES
    ('Rice Meals', 'Biryani, khichuri, rice and curry'),
    ('Snacks',     'Singara, samosa, puri'),
    ('Beverages',  'Tea, coffee, juice'),
    ('Desserts',   'Sweets and baked goods');

INSERT INTO allergen (allergen_name, description) VALUES
    ('Peanuts', 'Peanuts and peanut oil'),
    ('Dairy',   'Milk, ghee, butter, cheese'),
    ('Gluten',  'Wheat, barley, rye'),
    ('Eggs',    'Eggs and egg products'),
    ('Seafood', 'Fish and shellfish');

INSERT INTO payment_method (method_name) VALUES
    ('bKash'), ('Nagad'), ('Cash on Pickup');

INSERT INTO issue_category (category_name) VALUES
    ('Electrical'), ('Plumbing'), ('Cleanliness'), ('Safety'), ('Internet');

-- ---------------------------------------------------------------------
-- CampusBites sample menu (Food Discovery demo data)
-- ---------------------------------------------------------------------
-- Seven dishes from the approved demo seller karim@campus.edu, tagged with
-- allergens, and one daily listing each. Cut-off times are RELATIVE to
-- NOW(), so the demo and the tests work on any day:
--   * 5 open listings      (cut-off 4 hours from now, stock left)
--   * Egg Puri             (cut-off 2 hours AGO -> closed, hidden from /food)
--   * Rasmalai             (available_quantity = 0 -> sold out, hidden)
-- A listing's cut-off is listing_date + order_cutoff_time, so both columns
-- are cut from the same moment with DATE(...) and TIME(...).

-- The dishes. CROSS JOIN pairs every row of v with Karim's seller profile;
-- the JOIN on food_category turns each category NAME into its id.
INSERT INTO menu_item (seller_id, category_id, item_name, description)
SELECT sp.seller_id, fc.category_id, v.item_name, v.description
FROM (
              SELECT 1 AS n, 'Chicken Biryani' AS item_name, 'Rice Meals' AS category_name,
                     'Kacchi-style chicken biryani with potato and a boiled egg on the side, cooked in ghee.' AS description
    UNION ALL SELECT 2, 'Vegetable Khichuri', 'Rice Meals', 'Rice and moong dal khichuri with mixed vegetables. No dairy, no egg.'
    UNION ALL SELECT 3, 'Beef Singara',       'Snacks',     'Crispy wheat-pastry singara filled with spiced minced beef and potato.'
    UNION ALL SELECT 4, 'Peanut Jhal Muri',   'Snacks',     'Puffed rice tossed with roasted peanuts, onion, chilli and mustard oil.'
    UNION ALL SELECT 5, 'Milk Tea',           'Beverages',  'Strong cha with full-cream milk and sugar, served hot.'
    UNION ALL SELECT 6, 'Egg Puri',           'Snacks',     'Deep-fried wheat puri stuffed with spiced egg.'
    UNION ALL SELECT 7, 'Rasmalai',           'Desserts',   'Soft chhena dumplings soaked in sweet cardamom milk.'
) AS v
JOIN food_category fc ON fc.category_name = v.category_name
CROSS JOIN seller_profile sp
JOIN users u ON u.user_id = sp.user_id
WHERE u.email = 'karim@campus.edu'
ORDER BY v.n;

-- Allergen tags (MENU_ITEM M:N ALLERGEN), matched by dish and allergen NAME.
-- Vegetable Khichuri has none.
INSERT INTO filters (item_id, allergen_id)
SELECT mi.item_id, a.allergen_id
FROM (
              SELECT 'Chicken Biryani' AS item_name, 'Dairy' AS allergen_name
    UNION ALL SELECT 'Chicken Biryani',  'Eggs'
    UNION ALL SELECT 'Beef Singara',     'Gluten'
    UNION ALL SELECT 'Peanut Jhal Muri', 'Peanuts'
    UNION ALL SELECT 'Milk Tea',         'Dairy'
    UNION ALL SELECT 'Egg Puri',         'Gluten'
    UNION ALL SELECT 'Egg Puri',         'Eggs'
    UNION ALL SELECT 'Rasmalai',         'Dairy'
) AS v
JOIN menu_item mi ON mi.item_name    = v.item_name
JOIN allergen a   ON a.allergen_name = v.allergen_name;

-- Today's listings. v.cutoff is one moment (e.g. NOW() + 4 hours); DATE()
-- and TIME() split it into listing_date and order_cutoff_time.
INSERT INTO daily_listing (item_id, pickup_id, listing_date, unit_price, available_quantity, order_cutoff_time)
SELECT mi.item_id, p.pickup_id, DATE(v.cutoff), v.unit_price, v.quantity, TIME(v.cutoff)
FROM (
              SELECT 1 AS n, 'Chicken Biryani' AS item_name, 'Cafeteria Counter' AS location_name,
                     120.00 AS unit_price, 15 AS quantity, DATE_ADD(NOW(), INTERVAL 4 HOUR) AS cutoff
    UNION ALL SELECT 2, 'Vegetable Khichuri', 'Main Lobby Desk',      80.00, 10, DATE_ADD(NOW(), INTERVAL 4 HOUR)
    UNION ALL SELECT 3, 'Beef Singara',       'Annex North Entrance', 15.00, 40, DATE_ADD(NOW(), INTERVAL 4 HOUR)
    UNION ALL SELECT 4, 'Peanut Jhal Muri',   'Main Lobby Desk',      30.00, 20, DATE_ADD(NOW(), INTERVAL 4 HOUR)
    UNION ALL SELECT 5, 'Milk Tea',           'Cafeteria Counter',    20.00, 50, DATE_ADD(NOW(), INTERVAL 4 HOUR)
    UNION ALL SELECT 6, 'Egg Puri',           'Cafeteria Counter',    25.00, 30, DATE_SUB(NOW(), INTERVAL 2 HOUR)
    UNION ALL SELECT 7, 'Rasmalai',           'Main Lobby Desk',      60.00,  0, DATE_ADD(NOW(), INTERVAL 4 HOUR)
) AS v
JOIN menu_item mi   ON mi.item_name    = v.item_name
JOIN pickup_point p ON p.location_name = v.location_name
ORDER BY v.n;
