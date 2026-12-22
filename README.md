# BookNest – Book Publication & Selling Platform

**BookNest** is a complete full-stack Book Publication and Online Bookstore web application built for a Diploma final-year project using **PHP**, **MySQL (PDO)**, **HTML5**, **CSS3**, **JavaScript**, and **Bootstrap 5**.

---

## Key Features

### Public Website
- **Home Page (`index.php`)**: Light baby-blue hero section, featured books, popular categories, and recently published books.
- **Browse Books (`books.php`)**: Search by title, author, or category, and filter by format (**eBook** or **Physical Book**) and price/recency sorting.
- **Book Details (`book_details.php`)**: View full description, ISBN, author bio, choose between eBook and Physical Book with independent pricing and live stock count, add to cart, and submit/read reader reviews & ratings.
- **Authentication**: Separate registration for Customers (`register_customer.php`) and Authors (`register_author.php`), plus unified role-based login (`login.php`).
- **About Us (`about.php`) & Contact Us (`contact.php`)**: Publishing workflow info and database-backed contact inquiry form.

### Customer Panel (`customer/`)
- View order summary and recent orders (`dashboard.php`).
- Manage shopping cart quantities and remove items (`cart.php`).
- Checkout with physical delivery address capture, server-side price/stock validation, automatic physical stock deduction, and clearly labelled **Demo Payment Mode** (`checkout.php`).
- Track physical delivery status (`placed` -> `processing` -> `shipped` -> `delivered`) and view order history (`orders.php`).
- Download purchased eBooks securely (`ebooks.php` -> `download_ebook.php`).
- Update profile and change password (`profile.php`).

### Author Panel (`author/`)
- Author overview with published/pending book counts, total books sold, and earnings (`dashboard.php`).
- Create and edit author profile, pen name, bio, and payout details (`profile.php`).
- Submit new books with cover image upload, eBook PDF upload, format selection (**eBook**, **Physical Book**, or **Both**), **independent prices** for eBook vs. physical book, and initial stock (`submit_book.php`).
- Edit book details, update eBook and physical book prices independently, adjust stock, and check admin approval status (`books.php`, `edit_book.php`).
- View sales history, copies sold, commission share, and payout status (`sales.php`).

### Admin Panel (`admin/`)
- Executive dashboard with 6 KPIs: Total Customers, Total Authors, Total Published Books, Pending Approvals, Total Orders, and Total Paid Revenue (`dashboard.php`).
- Review submitted books, inspect PDFs, and Approve or Reject with remarks (`submissions.php`).
- Manage published books, toggle Featured status, update prices and stock (`books.php`).
- Manage book categories (`categories.php`).
- Manage customer orders and update physical shipping status (`orders.php`).
- Audit payment records (`payments.php`).
- View sales reports by format and mark author commission payouts as Paid (`commissions.php`).
- Manage customers (`customers.php`), authors & royalty rates (`authors.php`), reviews (`reviews.php`), and contact messages (`messages.php`).

---

## Project Folder Structure

```text
booknest/
├── config/
│   ├── config.php              # App constants, base URL, upload limits, payment mode
│   ├── db.php                  # PDO database connection
│   └── payment_config.php      # Demo payment mode & Razorpay-ready gateway adapter
├── database/
│   └── booknest.sql            # MySQL schema (15+ tables) and sample data
├── includes/
│   ├── init.php                # Secure sessions, CSRF tokens, RBAC helpers, flash messages
│   ├── functions.php           # Shared utilities and file upload validators
│   ├── navbar.php              # Reusable public navbar
│   ├── footer.php              # Reusable public footer
│   ├── book_card.php           # Reusable book card component
│   ├── dashboard_sidebar.php   # Reusable dashboard sidebar (Customer/Author/Admin)
│   └── dashboard_footer.php    # Dashboard layout closing tags & scripts
├── assets/
│   ├── css/style.css           # Clean baby-blue & white student theme
│   ├── js/main.js              # Format selector & form toggles
│   └── img/default-cover.png   # Fallback cover image
├── uploads/
│   ├── covers/                 # Uploaded book cover images
│   └── ebooks/                 # Protected eBook PDFs (.htaccess denies direct URL access)
├── customer/                   # Customer panel pages
├── author/                     # Author panel pages
├── admin/                      # Admin panel pages
├── index.php
├── about.php
├── books.php
├── book_details.php
├── cart_action.php
├── download_ebook.php
├── register_customer.php
├── register_author.php
├── login.php
├── logout.php
└── contact.php
```

---

## How to Run with XAMPP

### 1. Copy Project to XAMPP `htdocs`
1. Install **XAMPP** (with Apache and MySQL/MariaDB).
2. Copy the `booknest` folder into your XAMPP web root:
   ```text
   C:\xampp\htdocs\booknest
   ```
3. Open **XAMPP Control Panel** and click **Start** for both **Apache** and **MySQL**.

### 2. Import the MySQL Database
1. Open your browser and go to `http://localhost/phpmyadmin`.
2. Click the **Import** tab at the top (you do not need to create the database manually because `booknest.sql` creates `booknest_db`).
3. Click **Choose File** and select:
   ```text
   C:\xampp\htdocs\booknest\database\booknest.sql
   ```
4. Scroll down and click **Import** (or **Go**).
5. Verify that `booknest_db` now appears in the left sidebar with all 16 tables (`users`, `authors`, `categories`, `books`, `book_formats`, `book_prices`, `inventory`, `book_submissions`, `cart`, `orders`, `order_items`, `payments`, `downloads`, `reviews`, `commissions`, `contact_messages`).

### 3. Verify Database Configuration
Check `config/config.php` if your MySQL port or credentials differ from XAMPP defaults:
```php
define('DB_HOST', '127.0.0.1');
define('DB_PORT', '3306');
define('DB_NAME', 'booknest_db');
define('DB_USER', 'root');
define('DB_PASS', '');
```

### 4. Open the Website
Visit:
```text
http://localhost/booknest/
```

---

## Demo Login Accounts

On the first page load, `includes/init.php` automatically initializes genuine PHP `password_hash()` bcrypt hashes for the seeded demo users:

| Role | Email | Password |
| :--- | :--- | :--- |
| **Admin** | `admin@booknest.local` | `Admin@123` |
| **Author 1** | `aarav@booknest.local` | `Author@123` |
| **Author 2** | `meera@booknest.local` | `Author@123` |
| **Customer** | `priya@booknest.local` | `Customer@123` |

---

## Security Features Implemented
- **Prepared Statements (PDO)**: All database queries use parameterized prepared statements with `ATTR_EMULATE_PREPARES => false`.
- **Password Hashing**: Passwords are stored using `password_hash(..., PASSWORD_DEFAULT)` and verified with `password_verify()`.
- **CSRF Protection**: All POST forms include a session-bound `csrf_token` validated via `hash_equals()`.
- **Role-Based Access Control**: Every Customer, Author, and Admin route enforces `require_role(...)`.
- **Secure eBook Downloads**: `uploads/ebooks/.htaccess` blocks direct URL access; downloads go through `download_ebook.php`, which verifies a paid order item before streaming the PDF.
- **Upload Validation**: Cover images and PDFs are validated by size, extension, `finfo` MIME type, and `%PDF-` magic header bytes.
- **Server-Side Price & Stock Checks**: Cart and checkout calculate totals from `book_prices` on the server and lock/decrement `inventory` inside a MySQL transaction.

---

## Payment Mode & Razorpay Readiness
By default, `PAYMENT_MODE` in `config/config.php` is set to `'demo'`. Checkout supports Author-Direct UPI QR verification (with UTR, screenshot upload, and OCR/duplicate checks) as well as Cash on Delivery (COD) for physical books, plus BookNest's subscription UPI QR workflow (0% sales commission).

---

## Deploying via Git & GitHub

1. **Create an empty repository on GitHub** (do not initialize it with a README or `.gitignore` since they are already committed locally).
2. **Push from the local project folder**:
   ```bash
   cd "C:\Users\Admin\.gemini\antigravity\scratch\booknest"
   git remote add origin https://github.com/<your-username>/booknest.git
   git branch -M main
   git push -u origin main
   ```
3. **Configure on a server / host**:
   - Clone or pull from your GitHub repository into your web root.
   - Import `database/booknest.sql` into MySQL / MariaDB.
   - Either set environment variables (`DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS`) or copy `config/config.local.php.example` to `config/config.local.php` and fill in your host database credentials.
   - Ensure `uploads/` subdirectories are writable by the web server (`chmod -R 755 uploads`).
