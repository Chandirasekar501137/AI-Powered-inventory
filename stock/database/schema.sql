CREATE DATABASE IF NOT EXISTS inventory_ai CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE inventory_ai;

CREATE TABLE IF NOT EXISTS items (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    item_code VARCHAR(40) NOT NULL UNIQUE,
    item_name VARCHAR(150) NOT NULL,
    item_type ENUM('Stationary','Food','Others') NOT NULL DEFAULT 'Others',
    mrp DECIMAL(12,2) NOT NULL DEFAULT 0,
    gst_percent DECIMAL(5,2) NOT NULL DEFAULT 0,
    stock_qty INT NOT NULL DEFAULT 0,
    reorder_level INT NOT NULL DEFAULT 10,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS vendors (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    vendor_name VARCHAR(150) NOT NULL,
    vendor_type VARCHAR(80) NOT NULL,
    contact_no VARCHAR(30) NOT NULL,
    email VARCHAR(160) NOT NULL,
    contact_person VARCHAR(120) NOT NULL,
    address TEXT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS purchase_orders (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    po_number VARCHAR(30) NOT NULL UNIQUE,
    vendor_id INT UNSIGNED NOT NULL,
    status ENUM('Draft','Sent','Received') NOT NULL DEFAULT 'Draft',
    total_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (vendor_id) REFERENCES vendors(id)
);

CREATE TABLE IF NOT EXISTS purchase_order_items (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    purchase_order_id INT UNSIGNED NOT NULL,
    item_id INT UNSIGNED NOT NULL,
    quantity INT NOT NULL,
    unit_price DECIMAL(12,2) NOT NULL,
    FOREIGN KEY (purchase_order_id) REFERENCES purchase_orders(id) ON DELETE CASCADE,
    FOREIGN KEY (item_id) REFERENCES items(id)
);

CREATE TABLE IF NOT EXISTS stock_movements (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    item_id INT UNSIGNED NOT NULL,
    movement_type ENUM('Entry','Issue') NOT NULL,
    quantity INT NOT NULL,
    party_name VARCHAR(150) DEFAULT NULL,
    party_mobile VARCHAR(30) DEFAULT NULL,
    reference_no VARCHAR(50) DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (item_id) REFERENCES items(id)
);

CREATE TABLE IF NOT EXISTS settings (
    setting_key VARCHAR(80) PRIMARY KEY,
    setting_value TEXT NOT NULL
);

INSERT INTO settings (setting_key, setting_value) VALUES
('gmail_enabled', '0'), ('gmail_email', ''), ('gmail_app_password', '')
ON DUPLICATE KEY UPDATE setting_key = VALUES(setting_key);

INSERT INTO items (item_code, item_name, item_type, mrp, gst_percent, stock_qty, reorder_level) VALUES
('STN-001','A4 Copier Paper','Stationary',320,18,7,10),
('STN-002','Blue Ball Pen','Stationary',12,18,42,10),
('FOD-001','Mineral Water 1L','Food',20,5,4,10),
('OTH-001','Cleaning Liquid','Others',180,18,16,10)
ON DUPLICATE KEY UPDATE item_code = VALUES(item_code);

INSERT INTO vendors (vendor_name, vendor_type, contact_no, email, contact_person, address) VALUES
('Metro Office Supplies','Stationery Distributor','9876543210','vendor@example.com','Anita Sharma','12 Market Road, Bengaluru'),
('FreshCart Wholesale','Food & Beverage','9876501234','orders@example.com','Ravi Kumar','8 Industrial Estate, Hyderabad');
