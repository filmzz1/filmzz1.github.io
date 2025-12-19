-- สร้างฐานข้อมูล (ถ้ายังไม่ได้สร้าง)
-- CREATE DATABASE pos_db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
-- USE pos_db;

-- ตารางโต๊ะ
CREATE TABLE tables (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(50) NOT NULL
);

-- เมนูอาหาร
CREATE TABLE menu_items (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(100) NOT NULL,
  price DECIMAL(10,2) NOT NULL
);

-- ออเดอร์
CREATE TABLE orders (
  id INT AUTO_INCREMENT PRIMARY KEY,
  table_id INT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  status ENUM('open','paid') NOT NULL DEFAULT 'open',
  payment_method ENUM('none','cash','transfer') NOT NULL DEFAULT 'none',
  FOREIGN KEY (table_id) REFERENCES tables(id)
);

-- รายการอาหารในแต่ละออเดอร์
CREATE TABLE order_items (
  id INT AUTO_INCREMENT PRIMARY KEY,
  order_id INT NOT NULL,
  menu_item_id INT NOT NULL,
  qty INT NOT NULL,
  price DECIMAL(10,2) NOT NULL,
  FOREIGN KEY (order_id) REFERENCES orders(id),
  FOREIGN KEY (menu_item_id) REFERENCES menu_items(id)
);

-- ตัวอย่างโต๊ะ
INSERT INTO tables (name) VALUES
('โต๊ะ 1'), ('โต๊ะ 2'), ('โต๊ะ 3'), ('โต๊ะ 4');

-- ตัวอย่างเมนู
INSERT INTO menu_items (name, price) VALUES
('ข้าวกะเพราหมูกรอบ', 55.00),
('ข้าวผัดกุ้ง', 60.00),
('ผัดไทยกุ้งสด', 65.00),
('น้ำเปล่า', 10.00),
('โค้ก', 20.00);
-- สร้างฐานข้อมูล (ถ้ายังไม่ได้สร้าง)
-- CREATE DATABASE pos_db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
-- USE pos_db;

-- ตารางโต๊ะ
CREATE TABLE tables (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(50) NOT NULL
);

-- เมนูอาหาร
CREATE TABLE menu_items (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(100) NOT NULL,
  price DECIMAL(10,2) NOT NULL
);

-- ออเดอร์
CREATE TABLE orders (
  id INT AUTO_INCREMENT PRIMARY KEY,
  table_id INT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  status ENUM('open','paid') NOT NULL DEFAULT 'open',
  payment_method ENUM('none','cash','transfer') NOT NULL DEFAULT 'none',
  FOREIGN KEY (table_id) REFERENCES tables(id)
);

-- รายการอาหารในแต่ละออเดอร์
CREATE TABLE order_items (
  id INT AUTO_INCREMENT PRIMARY KEY,
  order_id INT NOT NULL,
  menu_item_id INT NOT NULL,
  qty INT NOT NULL,
  price DECIMAL(10,2) NOT NULL,
  FOREIGN KEY (order_id) REFERENCES orders(id),
  FOREIGN KEY (menu_item_id) REFERENCES menu_items(id)
);

-- ตัวอย่างโต๊ะ
INSERT INTO tables (name) VALUES
('โต๊ะ 1'), ('โต๊ะ 2'), ('โต๊ะ 3'), ('โต๊ะ 4');

-- ตัวอย่างเมนู
INSERT INTO menu_items (name, price) VALUES
('ข้าวกะเพราหมูกรอบ', 55.00),
('ข้าวผัดกุ้ง', 60.00),
('ผัดไทยกุ้งสด', 65.00),
('น้ำเปล่า', 10.00),
('โค้ก', 20.00);
