<?php
error_reporting(E_ALL);
ini_set('display_errors', 1); // เปิดโหมดโชว์ error

$host = "localhost";
$user = "your_username";     // XAMPP ปกติใช้ root
$pass = "your_password";         // ปกติไม่มีรหัสผ่าน
$dbname = "pos_db"; // ชื่อฐานข้อมูลที่เราสร้าง

$conn = new mysqli($host, $user, $pass, $dbname);

if ($conn->connect_error) {
    die("เชื่อมต่อฐานข้อมูลล้มเหลว: " . $conn->connect_error);
}

$conn->set_charset("utf8mb4");
?>
