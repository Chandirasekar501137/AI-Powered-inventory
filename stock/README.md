# StockPilot

AI-Based Inventory Demand Prediction & Automated Procurement System built with PHP, Bootstrap and MySQL.

## Setup

1. Start Apache and MySQL in XAMPP.
2. Open phpMyAdmin and import `database/schema.sql`.
3. Confirm database credentials in `config/database.php`.
4. Browse to `http://localhost/stock/`.

## Modules

- Overview dashboard with low-stock intelligence
- Item Master and Vendor Master
- Purchase Orders with multi-item selection and vendor email workflow
- AI Purchase Order recommendations for items below reorder level
- Stock Status, Stock Issue and Stock Movement audit trail
- Gmail integration settings

The app uses Bootstrap 5 from CDN, PDO prepared statements, and PHPMailer for Gmail SMTP delivery.

## Gmail purchase-order email

1. Run `composer install` in the project directory.
2. In Gmail, enable 2-Step Verification and create an app password for the account that will send purchase orders.
3. Open **Settings** in StockPilot, enable email sending, and save the Gmail address and app password.
4. Confirm the vendor has a valid email address in **Vendor Master**.

Purchase orders are saved as **Draft** if email delivery fails. The app displays the SMTP error; after a successful send, the order status changes to **Sent**. Gmail SMTP uses `smtp.gmail.com` over STARTTLS on port 587.
