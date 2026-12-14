-- phpMyAdmin SQL Dump
-- version 5.2.1
-- https://www.phpmyadmin.net/
--
-- Host: 127.0.0.1
-- Generation Time: Sep 01, 2026 at 03:47 PM
-- Server version: 10.4.32-MariaDB
-- PHP Version: 8.2.12

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- Database: `inventory_db`
--

-- --------------------------------------------------------

--
-- Table structure for table `activity`
--

CREATE TABLE `activity` (
  `Activity_ID` int(11) NOT NULL,
  `Activity_Type` enum('ADD PRODUCT','Stock Addition','PURCHASE ORDER','SALE','EXCHANGE','RETURN_SUPPLIER','ADJUSTMENT','RETURN','EOD','SOD','VOID') NOT NULL,
  `Activity_Number` varchar(50) NOT NULL,
  `is_Online` enum('Yes','No') NOT NULL DEFAULT 'No',
  `Transaction_Date` timestamp NOT NULL DEFAULT current_timestamp(),
  `Processed_By` int(11) DEFAULT NULL,
  `Approved_By` int(11) DEFAULT NULL,
  `Received_By` int(11) DEFAULT NULL,
  `Rider_Name` varchar(100) DEFAULT NULL,
  `Reference_ID` int(11) DEFAULT NULL,
  `Customer_ID` int(11) DEFAULT NULL,
  `Customer_address_ID` int(11) DEFAULT NULL,
  `Supplier_ID` int(11) DEFAULT NULL,
  `Status` varchar(50) DEFAULT NULL,
  `Is_Exchange` tinyint(4) NOT NULL DEFAULT 0,
  `Exchange_Item_ID` int(11) DEFAULT NULL,
  `Exchange_Credit` decimal(12,2) DEFAULT 0.00,
  `Exchange_Difference` decimal(12,2) NOT NULL DEFAULT 0.00,
  `Notes` text DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `activity_details`
--

CREATE TABLE `activity_details` (
  `Detail_ID` int(11) NOT NULL,
  `Activity_ID` int(11) DEFAULT 0,
  `rtv_ID` int(11) NOT NULL,
  `Variant_ID` int(11) NOT NULL,
  `Quantity` int(11) NOT NULL,
  `Previous_Stock` int(11) NOT NULL,
  `New_Stock` int(11) NOT NULL,
  `Unit_Price` decimal(10,2) NOT NULL,
  `Subtotal` decimal(12,2) GENERATED ALWAYS AS (abs(`Quantity`) * `Unit_Price`) STORED
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `audit_details`
--

CREATE TABLE `audit_details` (
  `Detail_ID` int(11) NOT NULL,
  `Audit_ID` int(11) NOT NULL,
  `Variant_ID` int(11) NOT NULL,
  `Expected_Qty` int(11) NOT NULL,
  `Counted_Qty` int(11) NOT NULL,
  `Variance` int(11) NOT NULL,
  `Reason` varchar(255) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `cart_action_logs`
--

CREATE TABLE `cart_action_logs` (
  `log_id` int(11) NOT NULL,
  `user_id` int(11) DEFAULT NULL,
  `action_type` varchar(50) DEFAULT NULL,
  `item_details` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `category`
--

CREATE TABLE `category` (
  `Category_ID` int(11) NOT NULL,
  `Category_Name` varchar(100) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `category`
--

INSERT INTO `category` (`Category_ID`, `Category_Name`) VALUES
(3, 'Bag'),
(4, 'Jersey'),
(1, 'Shoes'),
(2, 'Slides'),
(6, 'Sock-Freebies'),
(5, 'Socks');

-- --------------------------------------------------------

--
-- Table structure for table `colors`
--

CREATE TABLE `colors` (
  `Color_ID` int(11) NOT NULL,
  `Color_Name` varchar(50) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `colors`
--

INSERT INTO `colors` (`Color_ID`, `Color_Name`) VALUES
(12, 'Assorted'),
(2, 'Black'),
(5, 'Blue'),
(11, 'Core Black'),
(10, 'Elemental Blue'),
(13, 'Gold / Yellow'),
(6, 'Gray'),
(3, 'Grey'),
(17, 'Mauve Pop & Royal Sapphire'),
(14, 'Mineral Slate'),
(15, 'Photon Dust/Pencil Point/Grey'),
(19, 'PINK'),
(18, 'purple'),
(4, 'Red'),
(1, 'White');

-- --------------------------------------------------------

--
-- Table structure for table `customer`
--

CREATE TABLE `customer` (
  `Customer_ID` int(11) NOT NULL,
  `First_Name` varchar(50) DEFAULT NULL,
  `Last_Name` varchar(50) DEFAULT NULL,
  `Username` varchar(100) DEFAULT NULL,
  `Email` varchar(200) DEFAULT NULL,
  `Password_Hash` varchar(255) DEFAULT NULL,
  `Is_Verified` tinyint(1) NOT NULL DEFAULT 0,
  `Gender` enum('Male','Female') DEFAULT NULL,
  `FB_Name` varchar(50) NOT NULL,
  `Contact_Number` varchar(15) DEFAULT NULL,
  `FB_Link` varchar(100) DEFAULT NULL,
  `Delivery_Address` varchar(100) DEFAULT NULL,
  `Created_At` timestamp NOT NULL DEFAULT current_timestamp(),
  `Full_Name` varchar(200) DEFAULT NULL,
  `Address` text DEFAULT NULL,
  `Address_Street` varchar(255) DEFAULT NULL,
  `Address_Barangay` varchar(255) DEFAULT NULL,
  `Address_City` varchar(255) DEFAULT NULL,
  `Address_Province` varchar(255) DEFAULT NULL,
  `Address_Postal` varchar(50) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `customer`
--

INSERT INTO `customer` (`Customer_ID`, `First_Name`, `Last_Name`, `Username`, `Email`, `Password_Hash`, `Is_Verified`, `Gender`, `FB_Name`, `Contact_Number`, `FB_Link`, `Delivery_Address`, `Created_At`, `Full_Name`, `Address`, `Address_Street`, `Address_Barangay`, `Address_City`, `Address_Province`, `Address_Postal`) VALUES
(1, NULL, NULL, NULL, NULL, NULL, 0, NULL, 'Andres', '123590901', 'https://www.facebook.com/', 'Las Pinas City', '2026-02-01 16:34:36', NULL, NULL, NULL, NULL, NULL, NULL, NULL),
(2, 'Francine', 'Obis', NULL, NULL, NULL, 0, 'Female', 'Francine Mei Ramirez Obis', '09093105011', '', '2807 West Magnolia Boulevard', '2026-03-25 04:35:14', NULL, NULL, NULL, NULL, NULL, NULL, NULL),
(3, 'Francine', 'Obis', NULL, NULL, NULL, 0, 'Female', 'Francine Mei ramirez obis', '09293889908', '', 'Brgy. Bayanan Muntinlupa City', '2026-03-25 04:35:35', NULL, NULL, NULL, NULL, NULL, NULL, NULL),
(4, 'Aleia ', 'Xyra', NULL, NULL, NULL, 0, '', '', '0912345671', '', '', '2026-03-26 01:03:30', NULL, NULL, NULL, NULL, NULL, NULL, NULL),
(5, 'Elmo', 'Elmo Magdalena', NULL, NULL, NULL, 0, '', '', '09787867163', '', '', '2026-03-27 01:17:21', NULL, NULL, NULL, NULL, NULL, NULL, NULL),
(6, 'Liza ', 'Soberano', NULL, NULL, NULL, 0, 'Female', 'Liza', '0987913412421', '', 'Las Pinas City', '2026-05-20 08:41:10', NULL, NULL, NULL, NULL, NULL, NULL, NULL),
(7, 'Wonwoo', 'Jeon', NULL, NULL, NULL, 0, 'Male', 'Wonwoo', '', '', 'Taguig City', '2026-06-23 09:18:14', NULL, NULL, NULL, NULL, NULL, NULL, NULL),
(8, 'Xyrylle', 'Matiga', 'xxryie', 'xxx.nishimura@gmail.com', '$2y$10$7zcYzNa6GbeSQdm0WvlOi.XClmFNz/0XY2GHI97AKUkIu03uh/rHC', 1, NULL, '', '09919310913', NULL, 'Blk 12 Lot 8\nProject 4, Quezon City\nMetro Manila, 1101', '2026-07-11 04:45:44', 'Xyrylle Matiga', 'Blk 12 Lot 8\nProject 4, Quezon City\nMetro Manila, 1101', 'Blk 12 Lot 8', 'Project 4', 'Quezon City', 'Metro Manila', '1101'),
(9, 'Silver', 'Bullet', 'silverbullet', 'biancatuazon2004@gmail.com', '$2y$10$nuee7Q.uIMJE93GjbA1i..UUVoWFi5Bn1zliaK8wKUMFLuSL/h.rO', 1, NULL, '', '09623948065', NULL, '2807 West Magnolia Boulevard\nBinondo, Manila\nMetro Manila, 1006', '2026-07-16 07:28:38', 'Silver Bullet', '2807 West Magnolia Boulevard\nBinondo, Manila\nMetro Manila, 1006', '2807 West Magnolia Boulevard', 'Binondo', 'Manila', 'Metro Manila', '1006'),
(10, 'Kurt', 'Metra', NULL, NULL, NULL, 0, '', '', '0993928496', '', '', '2026-07-16 09:05:55', NULL, NULL, NULL, NULL, NULL, NULL, NULL),
(11, 'Francine', 'Obis', 'France', '10cineeeee@gmail.com', '$2y$10$Lkhwkv3DHOkyqJJ56LVvm.AQkoM4bdC8JEw9RCV8aG8zTDSNVq8xe', 1, NULL, '', '09310987228', NULL, '2807 West Magnolia Boulevard\nBinondo, Manila\nMetro Manila, 1006', '2026-07-21 03:08:59', 'Francine Obis', '2807 West Magnolia Boulevard\nBinondo, Manila\nMetro Manila, 1006', '2807 West Magnolia Boulevard', 'Binondo', 'Manila', 'Metro Manila', '1006'),
(12, 'Shoyou', 'Lasin', 'sho123', 'xyairelsnmtg@gmail.com', '$2y$10$UIukBKeapF0nI69VSqvHLeWNKtMYXMjJftMpjnoPX5Y/q20Ess0Wm', 1, NULL, '', '09081276313', NULL, 'Blk 14 Lot 4\nPilar, City Of Las Piñas\nMetro Manila, 1740', '2026-07-27 06:00:25', 'Shoyou Lasin', 'Blk 14 Lot 4\nPilar, City Of Las Piñas\nMetro Manila, 1740', 'Blk 14 Lot 4', 'Pilar', 'City Of Las Piñas', 'Metro Manila', '1740'),
(13, 'Maxine', 'Lasin', 'max_in', 'shoyoumatiga@gmail.com', '$2y$10$OX8l1CfOC3SIM/c.NYYCrOEso2X.o61wau8uzBw1pDgCN4pbHu8LS', 1, NULL, '', '09081276313', NULL, 'Blk 1 Lot 22\nSucat, City Of Muntinlupa\nMetro Manila, 1770', '2026-08-23 06:52:33', NULL, 'Blk 1 Lot 22\nSucat, City Of Muntinlupa\nMetro Manila, 1770', 'Blk 1 Lot 22', 'Sucat', 'City Of Muntinlupa', 'Metro Manila', '1770'),
(14, 'Aleia Xyra', 'Matiga', 'aleiaxyra', 'aleiaxyra7@gmail.com', '$2y$10$ga1c5k9DzE/QxMOrlBF.n.hGUiDoBrBYYDLS9PKj/xg7jmykLCmqG', 1, NULL, '', '09171234567', NULL, 'Blk 12 Lot 8\nAlabang, City Of Muntinlupa\nMetro Manila, 1770', '2026-08-23 13:37:43', 'Aleia Xyra Matiga', 'Blk 12 Lot 8\nAlabang, City Of Muntinlupa\nMetro Manila, 1770', 'Blk 12 Lot 8', 'Alabang', 'City Of Muntinlupa', 'Metro Manila', '1770'),
(15, 'CLARICEL', 'OBIS', 'FranceTheGreat', 'obisfrancinemei@gmail.com', '$2y$10$8cCMPbtP7uN374jXwtSDm.9EOstnzduwGKmJVV4BFzaY/rBYPb7Ta', 1, NULL, '', '09876543211', NULL, '2807 West Magnolia Boulevard\nB. F. Homes, City Of Parañaque\nMetro Manila, 1700', '2026-08-23 14:47:42', 'CLARICEL OBIS', '2807 West Magnolia Boulevard\nB. F. Homes, City Of Parañaque\nMetro Manila, 1700', '2807 West Magnolia Boulevard', 'B. F. Homes', 'City Of Parañaque', 'Metro Manila', '1700');

-- --------------------------------------------------------

--
-- Table structure for table `customer_addresses`
--

CREATE TABLE `customer_addresses` (
  `Address_ID` int(11) NOT NULL,
  `Customer_ID` int(11) NOT NULL,
  `Label` enum('Home','Work','Other') NOT NULL DEFAULT 'Home',
  `Contact_Number` varchar(20) DEFAULT NULL,
  `Address_Street` varchar(255) DEFAULT NULL,
  `Address_Barangay` varchar(255) DEFAULT NULL,
  `Address_City` varchar(255) DEFAULT NULL,
  `Address_Province` varchar(255) DEFAULT NULL,
  `Address_Postal` varchar(50) DEFAULT NULL,
  `Full_Address` text DEFAULT NULL,
  `Is_Default` tinyint(1) NOT NULL DEFAULT 0,
  `Created_At` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `customer_addresses`
--

INSERT INTO `customer_addresses` (`Address_ID`, `Customer_ID`, `Label`, `Contact_Number`, `Address_Street`, `Address_Barangay`, `Address_City`, `Address_Province`, `Address_Postal`, `Full_Address`, `Is_Default`, `Created_At`) VALUES
(1, 8, 'Home', '09919310913', 'Blk 12 Lot 8', 'Project 4', 'Quezon City', 'Metro Manila', '1101', 'Blk 12 Lot 8\nProject 4, Quezon City\nMetro Manila, 1101', 1, '2026-07-27 08:20:00'),
(2, 9, 'Home', '09623948065', '2807 West Magnolia Boulevard', 'Binondo', 'Manila', 'Metro Manila', '1006', '2807 West Magnolia Boulevard\nBinondo, Manila\nMetro Manila, 1006', 1, '2026-07-27 08:20:00'),
(3, 11, 'Home', '09310987228', '2807 West Magnolia Boulevard', 'Binondo', 'Manila', 'Metro Manila', '1006', '2807 West Magnolia Boulevard\nBinondo, Manila\nMetro Manila, 1006', 1, '2026-07-27 08:20:00'),
(7, 12, 'Work', '', 'Blk 14 Lot 4', 'Pilar', 'City Of Las Piñas', 'Metro Manila', '1740', 'Blk 14 Lot 4\nPilar, City Of Las Piñas\nMetro Manila, 1740', 1, '2026-08-09 12:12:58'),
(8, 12, 'Home', '', 'Bl 1 Lot 2', 'Bayanan', 'City Of Muntinlupa', 'Metro Manila', '1770', 'Bl 1 Lot 2\nBayanan, City Of Muntinlupa\nMetro Manila, 1770', 0, '2026-08-09 12:33:23'),
(9, 13, 'Home', '', 'Blk 1 Lot 22', 'Sucat', 'City Of Muntinlupa', 'Metro Manila', '1770', 'Blk 1 Lot 22\nSucat, City Of Muntinlupa\nMetro Manila, 1770', 1, '2026-08-23 07:00:36'),
(10, 14, 'Home', '', 'Blk 12 Lot 8', 'Alabang', 'City Of Muntinlupa', 'Metro Manila', '1770', 'Blk 12 Lot 8\nAlabang, City Of Muntinlupa\nMetro Manila, 1770', 1, '2026-08-23 13:38:39'),
(11, 15, 'Home', '', '2807 West Magnolia Boulevard', 'New Alabang Village', 'City Of Muntinlupa', 'Metro Manila', '1770', '2807 West Magnolia Boulevard\nNew Alabang Village, City Of Muntinlupa\nMetro Manila, 1770', 0, '2026-08-23 14:49:33'),
(12, 15, 'Home', '', '2807 West Magnolia Boulevard', 'B. F. Homes', 'City Of Parañaque', 'Metro Manila', '1700', '2807 West Magnolia Boulevard\nB. F. Homes, City Of Parañaque\nMetro Manila, 1700', 1, '2026-08-23 14:56:04');

-- --------------------------------------------------------

--
-- Table structure for table `customer_orders`
--

CREATE TABLE `customer_orders` (
  `Order_ID` int(11) NOT NULL,
  `Customer_ID` int(11) NOT NULL,
  `Total_Amount` decimal(12,2) NOT NULL,
  `Status` varchar(50) DEFAULT 'PENDING',
  `Created_At` datetime DEFAULT current_timestamp(),
  `Payment_Method` varchar(50) DEFAULT NULL,
  `Proof_Of_Payment` varchar(255) DEFAULT NULL,
  `Delivery_Name` varchar(200) DEFAULT NULL,
  `Delivery_Phone` varchar(50) DEFAULT NULL,
  `Delivery_Address` text DEFAULT NULL,
  `Transaction_Number` varchar(50) DEFAULT NULL,
  `Order_Source` varchar(100) DEFAULT NULL,
  `Shipping_Fee` decimal(10,2) DEFAULT 0.00,
  `Points_Redeemed` int(11) DEFAULT 0,
  `Delivered_At` datetime DEFAULT NULL,
  `Handled_By` int(11) DEFAULT NULL,
  `Handled_Date` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `customer_order_items`
--

CREATE TABLE `customer_order_items` (
  `Item_ID` int(11) NOT NULL,
  `Order_ID` int(11) NOT NULL,
  `Product_ID` int(11) NOT NULL,
  `Variant_ID` int(11) DEFAULT NULL,
  `Quantity` int(11) NOT NULL,
  `Price` decimal(12,2) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `daily_audits`
--

CREATE TABLE `daily_audits` (
  `Audit_ID` int(11) NOT NULL,
  `Audit_Date` date NOT NULL,
  `Audit_Type` enum('SOD','EOD') NOT NULL,
  `Initiated_By` int(11) NOT NULL,
  `Approved_By` int(11) DEFAULT NULL,
  `Status` enum('PENDING','APPROVED') DEFAULT 'PENDING',
  `Created_At` timestamp NOT NULL DEFAULT current_timestamp(),
  `Updated_At` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `inventory`
--

CREATE TABLE `inventory` (
  `Inventory_ID` int(11) NOT NULL,
  `Variant_ID` int(11) NOT NULL,
  `Quantity_In_Stock` int(11) NOT NULL DEFAULT 0,
  `Last_Updated` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `inventory`
--

INSERT INTO `inventory` (`Inventory_ID`, `Variant_ID`, `Quantity_In_Stock`, `Last_Updated`) VALUES
(5, 1, 9, '2026-08-21 11:57:38'),
(6, 2, 3, '2026-08-23 16:11:32'),
(7, 3, 2, '2026-08-21 11:12:38'),
(8, 4, 12, '2026-08-21 11:36:48'),
(9, 5, 7, '2026-08-18 18:43:47'),
(13, 9, 5, '2026-08-21 10:47:29'),
(14, 10, 5, '2026-07-27 11:22:57'),
(15, 11, 11, '2026-07-28 05:38:15'),
(16, 12, 6, '2026-08-18 19:46:44'),
(17, 13, 4, '2026-08-23 17:56:11'),
(18, 14, 25, '2026-08-23 16:14:40'),
(19, 15, 26, '2026-08-24 06:47:30'),
(20, 16, 18, '2026-08-17 19:37:01'),
(21, 18, 35, '2026-08-22 08:15:28'),
(22, 19, 3, '2026-08-22 05:41:41'),
(23, 20, 37, '2026-08-19 08:49:30'),
(24, 21, 25, '2026-08-22 05:17:45'),
(25, 22, 5, '2026-08-17 19:03:16'),
(26, 23, 1, '2026-08-24 06:47:30'),
(27, 24, 3, '2026-08-23 17:00:41'),
(28, 25, 9, '2026-08-23 13:31:05'),
(29, 26, 10, '2026-08-19 13:13:57'),
(31, 28, 6, '2026-08-23 16:03:29'),
(32, 29, 2, '2026-08-23 16:30:26'),
(33, 30, 4, '2026-08-20 04:43:03'),
(34, 32, 15, '2026-08-20 04:55:32'),
(36, 35, 4, '2026-08-23 16:42:16'),
(37, 36, 10, '2026-08-22 14:57:08'),
(38, 37, 20, '2026-08-20 05:41:28'),
(39, 38, 15, '2026-08-21 16:47:34'),
(40, 39, 14, '2026-08-22 06:31:39'),
(41, 40, 8, '2026-08-23 16:42:16'),
(42, 41, 13, '2026-08-23 15:13:57'),
(43, 43, 1, '2026-08-23 17:56:11'),
(44, 44, 4, '2026-08-23 17:00:41'),
(45, 45, 9, '2026-08-22 15:04:13'),
(46, 46, 5, '2026-08-22 15:14:39');

-- --------------------------------------------------------

--
-- Table structure for table `notifications`
--

CREATE TABLE `notifications` (
  `Notification_ID` int(11) NOT NULL,
  `User_ID` int(11) DEFAULT NULL,
  `Target_Role` varchar(50) DEFAULT NULL,
  `Type` varchar(50) DEFAULT NULL,
  `Message` text DEFAULT NULL,
  `Link` varchar(255) DEFAULT NULL,
  `Is_Read` tinyint(1) DEFAULT 0,
  `Created_At` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `notifications`
--

INSERT INTO `notifications` (`Notification_ID`, `User_ID`, `Target_Role`, `Type`, `Message`, `Link`, `Is_Read`, `Created_At`) VALUES
(1, NULL, 'ADMIN', 'LOW_STOCK', '4 product(s) are running low on stock. Click to view details.', NULL, 0, '2026-08-24 08:10:38');

-- --------------------------------------------------------

--
-- Table structure for table `pos_cart_sessions`
--

CREATE TABLE `pos_cart_sessions` (
  `user_id` int(11) NOT NULL,
  `cart_data` longtext DEFAULT NULL,
  `discount_percentage` decimal(5,2) DEFAULT 0.00,
  `discount_fixed` decimal(10,2) DEFAULT 0.00,
  `order_type` varchar(50) DEFAULT 'walk-in',
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `products`
--

CREATE TABLE `products` (
  `Product_ID` int(11) NOT NULL,
  `Brand` varchar(50) NOT NULL,
  `Category_ID` int(11) NOT NULL,
  `Product_Name` varchar(50) NOT NULL,
  `Code_Name` varchar(50) DEFAULT NULL,
  `Cost_Price` decimal(10,2) NOT NULL,
  `Selling_Price` decimal(10,2) NOT NULL,
  `Image_Path` varchar(255) DEFAULT NULL,
  `Status` enum('ACTIVE','INACTIVE','DISCONTINUED') DEFAULT 'ACTIVE',
  `Date_Added` timestamp NOT NULL DEFAULT current_timestamp(),
  `Updated_At` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `Avg_Rating` decimal(3,2) NOT NULL DEFAULT 0.00,
  `Review_Count` int(11) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `products`
--

INSERT INTO `products` (`Product_ID`, `Brand`, `Category_ID`, `Product_Name`, `Code_Name`, `Cost_Price`, `Selling_Price`, `Image_Path`, `Status`, `Date_Added`, `Updated_At`, `Avg_Rating`, `Review_Count`) VALUES
(1, 'Nike', 1, 'Nike Air Force 1 Low', 'NK-AF1-L', 4200.00, 5500.00, 'https://sneakernews.com/wp-content/uploads/2022/09/nike-air-force-1-low-white-grey-dv0788-100-8.jpg', 'ACTIVE', '2026-02-01 08:29:54', '2026-07-28 06:38:31', 4.00, 1),
(2, 'Adidas', 1, 'Adidas Ultraboost 22', 'AD-UB22', 6000.00, 7800.00, NULL, 'ACTIVE', '2026-02-01 08:29:54', '2026-02-01 08:29:54', 0.00, 0),
(3, 'Puma', 1, 'Puma RS-X Reinvention', 'PM-RSX', 4800.00, 6200.00, NULL, 'ACTIVE', '2026-02-01 08:29:54', '2026-02-01 08:29:54', 0.00, 0),
(4, 'Nike', 2, 'Nike Benassi Slides', 'NK-BEN', 1200.00, 1800.00, 'https://i.pinimg.com/originals/b3/fb/f9/b3fbf9540f88f49951e97ad743e518a0.jpg', 'ACTIVE', '2026-02-01 08:29:54', '2026-08-10 05:04:56', 5.00, 1),
(5, 'Adidas', 2, 'Adidas Adilette Comfort', 'AD-ADI', 1300.00, 1900.00, NULL, 'ACTIVE', '2026-02-01 08:29:54', '2026-07-28 06:49:41', 0.00, 0),
(6, 'Puma', 2, 'Puma Popcat Slides', 'PM-POP', 1100.00, 1700.00, NULL, 'ACTIVE', '2026-02-01 08:29:54', '2026-02-01 08:29:54', 0.00, 0),
(7, 'Nike', 3, 'Nike Brasilia Training Bag', 'NK-BRS', 2200.00, 3200.00, NULL, 'ACTIVE', '2026-02-01 08:29:54', '2026-02-01 08:29:54', 0.00, 0),
(8, 'Adidas', 3, 'Adidas Classic Backpack', 'AD-BACK', 2400.00, 3500.00, NULL, 'ACTIVE', '2026-02-01 08:29:54', '2026-02-01 08:29:54', 0.00, 0),
(9, 'Puma', 3, 'Puma Phase Backpack', 'PM-PHASE', 2000.00, 3000.00, NULL, 'ACTIVE', '2026-02-01 08:29:54', '2026-02-01 08:29:54', 0.00, 0),
(10, 'Nike', 4, 'Nike Dri-FIT Basketball Jersey', 'NK-JRSY', 1500.00, 2300.00, NULL, 'ACTIVE', '2026-02-01 08:29:54', '2026-02-01 08:29:54', 0.00, 0),
(11, 'Adidas', 4, 'Adidas Football Jersey', 'AD-JRSY', 1600.00, 2500.00, NULL, 'ACTIVE', '2026-02-01 08:29:54', '2026-02-01 08:29:54', 0.00, 0),
(12, 'Puma', 4, 'Puma Training Jersey', 'PM-JRSY', 1400.00, 2200.00, NULL, 'ACTIVE', '2026-02-01 08:29:54', '2026-02-01 08:29:54', 0.00, 0),
(13, 'Nike', 5, 'Nike Everyday Crew Socks', 'NK-SOCK', 500.00, 900.00, NULL, 'ACTIVE', '2026-02-01 08:29:54', '2026-02-01 08:29:54', 0.00, 0),
(14, 'Adidas', 5, 'Adidas Cushioned Crew Socks', 'AD-SOCK', 550.00, 950.00, NULL, 'ACTIVE', '2026-02-01 08:29:54', '2026-02-01 08:29:54', 0.00, 0),
(15, 'Puma', 5, 'Puma Sports Socks', 'PM-SOCK', 480.00, 850.00, NULL, 'ACTIVE', '2026-02-01 08:29:54', '2026-02-01 08:29:54', 0.00, 0),
(17, 'Nike', 1, 'Nike Fly by Mid 3', 'NIK-Assorted-RED', 2500.00, 3750.00, NULL, 'ACTIVE', '2026-03-25 09:54:49', '2026-03-25 09:54:49', 0.00, 0),
(18, 'Nike', 1, 'Nike Blazer Low', 'NIK-Assorted-GRA', 4500.00, 3100.00, 'https://cdn.shopify.com/s/files/1/1202/6102/products/nike-sb-blazer-low-gt-shoes-cool-grey-white-tide-pool-blue-1.jpeg?v=1462807535', 'ACTIVE', '2026-03-25 11:17:36', '2026-07-28 04:46:56', 0.00, 0),
(19, 'Adidas', 5, 'Crew socks', 'ADI-Assorted-BLA', 199.99, 299.00, 'https://assets.adidas.com/images/w_1880,f_auto,q_auto/8e52d9c367ac4604a08bafc9012ab62f_9366/IL5015_03_standard.jpg', 'ACTIVE', '2026-06-01 04:43:46', '2026-07-28 05:28:13', 5.00, 1),
(20, 'Adidas', 6, '3-Stripes High Crew Socks', 'ADI-10-WHI', 50.00, 51.00, 'https://assets.adidas.com/images/h_2000,f_auto,q_auto,fl_lossy,c_fill,g_auto/a505e319913f4a3dad8a310ed7adf218_9366/3-Stripes_High_Crew_Socks_3_Pairs_White_JV7416_01_01_00_standard.jpg', 'ACTIVE', '2026-06-01 17:27:14', '2026-08-22 15:00:14', 0.00, 0),
(21, 'Birkenstock', 2, 'Mayari', 'BIR-8-ELE', 1200.00, 1800.00, 'https://tse2.mm.bing.net/th/id/OIP.KMUaW1F6djytjDA9fR0fhwHaFN?r=0&rs=1&pid=ImgDetMain&o=7&rm=3', 'ACTIVE', '2026-06-29 15:50:27', '2026-07-28 05:35:29', 5.00, 1),
(22, 'adidas', 1, 'ADIZERO EVO SL EXO Shoes', 'ADI-8-COR', 1500.00, 2500.00, 'https://sneakernews.com/wp-content/uploads/2024/10/adidas-adizero-evo-sl-black-white-jp7149-1_1600ea.jpg?w=1200', 'ACTIVE', '2026-06-30 03:52:27', '2026-08-18 05:55:37', 5.00, 1),
(23, 'Nike', 2, 'Nike ReactX Rejuven8', 'NIK-8-BLA', 2500.00, 3750.00, 'https://pimpkicks.com.ph/cdn/shop/files/NikeReactXRejuven8TripleBlackMen_s2.jpg?v=1757397199', 'ACTIVE', '2026-06-30 04:10:38', '2026-07-20 06:31:49', 5.00, 1),
(24, 'adidas', 1, 'Anthony Edwards 2 Shoes', 'ADI-ASSORTED-ASS', 1500.00, 2250.00, 'https://assets.adidas.com/images/h_2000,f_auto,q_auto,fl_lossy,c_fill,g_auto/cd6ad4b020184ff59c8f946ef568aaa8_9366/Anthony_Edwards_2_Shoes_Black_JS3508_15_hover_standard.jpg', 'ACTIVE', '2026-08-06 17:06:12', '2026-08-18 18:02:14', 0.00, 0),
(25, 'Nike', 4, 'Lakers Icon Edition', 'NIK-S-GOL', 900.00, 1200.00, 'https://static.nike.com/a/images/t_PDP_936_v1/f_auto,q_auto:eco/a9de5c36-c3f9-498c-a1e8-48be750478b0/LAL+MNK+DF+SWGMN+JSY+ICN+22.png', 'ACTIVE', '2026-08-17 18:45:46', '2026-08-19 08:52:39', 5.00, 1),
(26, 'Adidas', 1, 'Adidas Ultraboost', '', 500.00, 1000.00, 'https://assets.adidas.com/images/w_1880,f_auto,q_auto/6f1f29d777e245acb3b107957440fa87_9366/HQ4199_HM5.jpg', 'ACTIVE', '2026-08-17 19:03:16', '2026-08-18 17:50:15', 0.00, 0),
(27, 'Nike', 3, 'Nike Utility Power 2.0', 'NIK-SMALL,31L-MIN', 1500.00, 2250.00, 'https://static.nike.com/a/images/t_web_pdp_535_v2/f_auto,u_9ddf04c7-2a9a-4d76-add1-d15af8f0263d,c_scale,fl_relative,w_1.0,h_1.0,fl_layer_apply/b48f3021-26dd-4646-a00f-b19375f4ed01/NK+UTILITY+M+POWER+DUFF+-+2.0.png', 'ACTIVE', '2026-08-18 05:15:49', '2026-08-19 08:55:00', 4.00, 1),
(28, 'Nike', 1, 'Nike Metcon 10', 'NIK-10-PHO', 1500.00, 2250.00, 'https://static.nike.com/a/images/t_web_pdp_535_v2/f_auto,u_9ddf04c7-2a9a-4d76-add1-d15af8f0263d,c_scale,fl_relative,w_1.0,h_1.0,fl_layer_apply/8ac9b2cf-4b50-4cdd-9f31-9186e33b1f42/M+NIKE+METCON+10.png', 'ACTIVE', '2026-08-18 05:32:38', '2026-08-18 18:07:55', 0.00, 0),
(29, 'NBA', 4, 'LeBron James 2015 Cleveland Cavaliers Hardwood Cla', 'NBA-S,M-BLU', 450.00, 675.00, 'https://nbastore.com.ph/cdn/shop/files/MNCCJY8628_PRIMARY_2400x.png?v=1759458311', 'ACTIVE', '2026-08-19 13:02:22', '2026-08-19 13:16:12', 0.00, 0),
(30, 'Nike', 3, 'Nike Brasilia Backpack', 'NIK-ONESIZE-BLA', 450.00, 675.00, 'https://encrypted-tbn0.gstatic.com/images?q=tbn:ANd9GcSTLlj9swvoVtiCOYzO5aUdKgpmkChc7nVMFnG7oQBFbFolnxGwFMfOQPw&s=10', 'ACTIVE', '2026-08-20 05:13:18', '2026-08-20 06:13:35', 0.00, 0),
(34, 'Puma', 1, 'Speedcat Snake Sneaker', 'PUM-SPSNSN', 2000.00, 2500.00, 'https://is4.fwrdassets.com/images/p/fw/z/PUMAF-WZ100_V1.jpg', 'ACTIVE', '2026-08-21 18:56:59', '2026-08-21 18:56:59', 0.00, 0),
(35, 'Puma', 1, 'Arizona Nylon Sneakers', 'PUM-ARNYSN', 2500.00, 3000.00, 'https://is4.revolveassets.com/images/p4/n/uv/PUMAS-WZ83_V2.jpg', 'ACTIVE', '2026-08-22 05:20:10', '2026-08-22 05:20:10', 0.00, 0),
(36, 'PUMA', 1, 'PUMA Tackle Sneakers', 'PUM-ASSORTED-ASS', 2500.00, 3750.00, 'https://images.puma.com/image/upload/f_auto,q_auto,b_rgb:fafafa,w_500,h_500/global/404456/05/sv01/fnd/PHL/fmt/png/PUMA-Tackle-Sneakers-Unisex', 'ACTIVE', '2026-08-22 08:25:58', '2026-08-23 06:20:09', 0.00, 0);

-- --------------------------------------------------------

--
-- Table structure for table `product_reviews`
--

CREATE TABLE `product_reviews` (
  `Review_ID` int(11) NOT NULL,
  `Sale_ID` int(11) NOT NULL,
  `Item_ID` int(11) NOT NULL,
  `Variant_ID` int(11) NOT NULL,
  `Product_ID` int(11) NOT NULL,
  `Customer_ID` int(11) DEFAULT NULL,
  `Rating` tinyint(4) NOT NULL CHECK (`Rating` >= 1 and `Rating` <= 5),
  `Comment` text DEFAULT NULL,
  `Image_Paths` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`Image_Paths`)),
  `Is_Active` tinyint(4) NOT NULL DEFAULT 1,
  `Created_At` timestamp NOT NULL DEFAULT current_timestamp(),
  `Updated_At` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `product_variants`
--

CREATE TABLE `product_variants` (
  `Variant_ID` int(11) NOT NULL,
  `Product_ID` int(11) NOT NULL,
  `Size_ID` int(11) NOT NULL,
  `Color_ID` int(11) NOT NULL,
  `SKU` varchar(50) NOT NULL,
  `Barcode` varchar(50) DEFAULT NULL,
  `Image` varchar(255) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `product_variants`
--

INSERT INTO `product_variants` (`Variant_ID`, `Product_ID`, `Size_ID`, `Color_ID`, `SKU`, `Barcode`, `Image`) VALUES
(1, 1, 3, 1, 'NK-AF1-WHT-09', '101998144027', 'https://sneakernews.com/wp-content/uploads/2022/09/nike-air-force-1-low-white-grey-dv0788-100-8.jpg'),
(2, 1, 4, 1, 'NK-AF1-WHT-10', '109343281414', 'https://sneakernews.com/wp-content/uploads/2022/09/nike-air-force-1-low-white-grey-dv0788-100-8.jpg'),
(3, 1, 3, 2, 'NK-AF1-BLK-09', '104362257545', 'https://sneakernews.com/wp-content/uploads/2024/10/nike-air-force-1-low-black-carbon-fiber-hf2886-001-3.jpg?w=1200'),
(4, 1, 4, 2, 'NK-AF1-BLK-10', '100187490227', 'https://sneakernews.com/wp-content/uploads/2024/10/nike-air-force-1-low-black-carbon-fiber-hf2886-001-3.jpg?w=1200'),
(5, 4, 2, 1, 'NK-BEN-WHT-08', '103063490139', ''),
(9, 18, 2, 6, 'NK-BL-GRAY-08', '100876048803', 'https://cdn.shopify.com/s/files/1/1202/6102/products/nike-sb-blazer-low-gt-shoes-cool-grey-white-tide-pool-blue-1.jpeg?v=1462807535'),
(10, 18, 3, 6, 'NK-BL-GRAY-09', '105827452618', 'https://cdn.shopify.com/s/files/1/1202/6102/products/nike-sb-blazer-low-gt-shoes-cool-grey-white-tide-pool-blue-1.jpeg?v=1462807535'),
(11, 18, 4, 6, 'NK-BL-GRAY-10', '102766748858', 'https://cdn.shopify.com/s/files/1/1202/6102/products/nike-sb-blazer-low-gt-shoes-cool-grey-white-tide-pool-blue-1.jpeg?v=1462807535'),
(12, 19, 10, 2, 'ADI-Assorted-BLA', '105742513450', 'https://assets.adidas.com/images/w_1880,f_auto,q_auto/8e52d9c367ac4604a08bafc9012ab62f_9366/IL5015_03_standard.jpg'),
(13, 20, 4, 1, 'ADI-10-WHI', '106174182102', 'https://assets.adidas.com/images/h_2000,f_auto,q_auto,fl_lossy,c_fill,g_auto/a505e319913f4a3dad8a310ed7adf218_9366/3-Stripes_High_Crew_Socks_3_Pairs_White_JV7416_01_01_00_standard.jpg'),
(14, 21, 2, 10, 'BIR-8-ELE', '106751678962', 'https://tse2.mm.bing.net/th/id/OIP.KMUaW1F6djytjDA9fR0fhwHaFN?r=0&rs=1&pid=ImgDetMain&o=7&rm=3'),
(15, 22, 2, 11, 'ADI-8-COR', '2090140549550', 'https://sneakernews.com/wp-content/uploads/2024/10/adidas-adizero-evo-sl-black-white-jp7149-1_1600ea.jpg?w=1200'),
(16, 23, 2, 2, 'NIK-8-BLA', '2090140549551', 'https://pimpkicks.com.ph/cdn/shop/files/NikeReactXRejuven8TripleBlackMen_s2.jpg?v=1757397199'),
(17, 24, 10, 12, 'ADI-ASSORTED-ASS', NULL, ''),
(18, 24, 11, 2, 'ADI-6-BLA', '6935266800023', 'https://assets.adidas.com/images/h_2000,f_auto,q_auto,fl_lossy,c_fill,g_auto/cd6ad4b020184ff59c8f946ef568aaa8_9366/Anthony_Edwards_2_Shoes_Black_JS3508_15_hover_standard.jpg'),
(19, 24, 11, 1, 'ADI-6-WHI', '4801981118601', 'https://assets.adidas.com/images/h_2000,f_auto,q_auto,fl_lossy,c_fill,g_auto/078fe5fd257047aca80994ce639d474b_9366/Anthony_Edwards_2_Shoes_Orange_JS3514_15_standard.jpg'),
(20, 25, 13, 13, 'NIK-S-GOL', '234567890865', 'https://static.nike.com/a/images/t_PDP_936_v1/f_auto,q_auto:eco/a9de5c36-c3f9-498c-a1e8-48be750478b0/LAL+MNK+DF+SWGMN+JSY+ICN+22.png'),
(21, 26, 4, 2, 'Adi-4-2-74DD', '123123123', 'https://assets.adidas.com/images/w_1880,f_auto,q_auto/6f1f29d777e245acb3b107957440fa87_9366/HQ4199_HM5.jpg'),
(22, 26, 5, 4, 'Adi-5-4-8D77', '123123124', 'https://sneakernews.com/wp-content/uploads/2020/06/adidas-ultra-boost-red-FY7123-2.jpg?w=1140'),
(23, 26, 5, 3, 'Adi-5-3-758D', '123123125', 'https://sneakerbardetroit.com/wp-content/uploads/2015/08/adidas-Ultra-Boost-Grey-681x4541.jpg'),
(24, 27, 20, 14, 'NIK-SMALL,31L-MIN', '990138924', 'https://static.nike.com/a/images/t_web_pdp_535_v2/f_auto,u_9ddf04c7-2a9a-4d76-add1-d15af8f0263d,c_scale,fl_relative,w_1.0,h_1.0,fl_layer_apply/b48f3021-26dd-4646-a00f-b19375f4ed01/NK+UTILITY+M+POWER+DUFF+-+2.0.png'),
(25, 28, 4, 15, 'NIK-10-PHO', '01243801974', 'https://static.nike.com/a/images/t_web_pdp_535_v2/f_auto,u_9ddf04c7-2a9a-4d76-add1-d15af8f0263d,c_scale,fl_relative,w_1.0,h_1.0,fl_layer_apply/8ac9b2cf-4b50-4cdd-9f31-9186e33b1f42/M+NIKE+METCON+10.png'),
(26, 29, 21, 5, 'NBA-S,M-BLU', '101010101010101', 'https://nbastore.com.ph/cdn/shop/files/MNCCJY8628_PRIMARY_2400x.png?v=1759458311'),
(28, 30, 22, 2, 'PO-21-BLACK', '10000101010101', 'https://encrypted-tbn0.gstatic.com/images?q=tbn:ANd9GcSTLlj9swvoVtiCOYzO5aUdKgpmkChc7nVMFnG7oQBFbFolnxGwFMfOQPw&s=10'),
(29, 30, 22, 4, 'PO-21-RED', NULL, ''),
(30, 30, 22, 3, 'PO-21-GREY', NULL, 'https://sportscentral.ph/cdn/shop/files/AURORA_DH7709-068_PHSFH000-2000.webp?v=1773509434'),
(31, 31, 10, 12, 'NIK-ASSORTED-ASS', NULL, ''),
(32, 31, 23, 4, 'NIK-BLACK-RED', '10101010000101010', ''),
(35, 24, 2, 2, 'ADI-XS-BLA', '101010100010101010', ''),
(36, 24, 11, 4, 'ADI-S-RED', '101010100010101011', ''),
(37, 24, 3, 2, 'ADI-S-BLA', '10100010100101010', ''),
(38, 24, 3, 4, 'ADI-XS-RED', '10100010100101011', ''),
(39, 24, 2, 4, 'ADI-M-RED', '101010001010100', ''),
(40, 34, 11, 15, 'Pum-11-15-9716', '37198410-', 'https://is4.fwrdassets.com/images/p/fw/z/PUMAF-WZ100_V1.jpg'),
(41, 35, 3, 17, 'Pum-3-17-64D0', '7890654321', 'https://is4.revolveassets.com/images/p4/n/uv/PUMAS-WZ83_V2.jpg'),
(42, 36, 10, 12, 'PUM-ASSORTED-ASS', NULL, ''),
(43, 36, 4, 4, 'PUM-10-RED', '345261729173', 'https://images.puma.com/image/upload/f_auto,q_auto,b_rgb:fafafa,w_500,h_500/global/404456/05/sv01/fnd/PHL/fmt/png/PUMA-Tackle-Sneakers-Unisex'),
(44, 36, 4, 1, 'PUM-10-WHI', '23613581937', 'https://images.puma.com/image/upload/f_auto,q_auto,b_rgb:fafafa,w_500,h_500/global/408550/04/sv01/fnd/PHL/fmt/png/Tacklette-Sneakers-Women'),
(45, 24, 3, 18, 'ADI-9-PUR', '684923105786', ''),
(46, 24, 3, 19, 'ADI-9-PIN', '7654321', '');

-- --------------------------------------------------------

--
-- Table structure for table `promotions`
--

CREATE TABLE `promotions` (
  `Promo_ID` int(11) NOT NULL,
  `Promo_Name` varchar(100) NOT NULL,
  `Discount_Type` enum('PERCENTAGE','FIXED','PROMOTIONAL_PRICE','B1T1') NOT NULL,
  `Discount_Value` decimal(10,2) DEFAULT 0.00,
  `Start_Date` date NOT NULL,
  `Start_DateTime` datetime DEFAULT NULL,
  `End_Date` date NOT NULL,
  `End_DateTime` datetime DEFAULT NULL,
  `Is_Active` tinyint(1) DEFAULT 1,
  `Created_At` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `promotion_products`
--

CREATE TABLE `promotion_products` (
  `Promo_ID` int(11) NOT NULL,
  `Product_ID` int(11) NOT NULL,
  `Original_Price` decimal(10,2) DEFAULT NULL,
  `Qty_Limit` int(11) DEFAULT NULL,
  `Qty_Used` int(11) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `purchase_orders`
--

CREATE TABLE `purchase_orders` (
  `Purchase_Order_ID` int(11) NOT NULL,
  `PO_Number` varchar(50) NOT NULL,
  `Variant_ID` int(11) NOT NULL,
  `Quantity_Ordered` int(11) NOT NULL,
  `Quantity_Received` int(11) DEFAULT 0,
  `Supplier_ID` int(11) NOT NULL,
  `User_ID` int(11) NOT NULL,
  `Cost_Price` decimal(10,2) NOT NULL,
  `Total_Cost` decimal(12,2) NOT NULL,
  `Order_Date` timestamp NOT NULL DEFAULT current_timestamp(),
  `Expected_Date` date DEFAULT NULL,
  `Received_Date` date DEFAULT NULL,
  `Status` enum('PENDING','RECEIVED','CANCELLED','APPROVED','REJECTED') DEFAULT 'PENDING',
  `Notes` text DEFAULT NULL,
  `Reason` text DEFAULT NULL,
  `Approved_By` varchar(50) NOT NULL,
  `Received_By` varchar(50) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `rtv_records`
--

CREATE TABLE `rtv_records` (
  `rtv_id` int(11) NOT NULL,
  `Variant_ID` int(11) DEFAULT NULL,
  `Supplier_ID` int(11) NOT NULL,
  `Quantity` int(11) NOT NULL,
  `Reason` text DEFAULT NULL,
  `Processor` varchar(255) DEFAULT NULL,
  `Authorized_by` varchar(255) DEFAULT NULL,
  `Created_At` timestamp NOT NULL DEFAULT current_timestamp(),
  `Status` varchar(50) NOT NULL DEFAULT 'PENDING',
  `Rider_Name` varchar(100) DEFAULT NULL,
  `PO_ID` int(11) DEFAULT NULL,
  `Sale_ID` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `sales`
--

CREATE TABLE `sales` (
  `Sale_ID` int(11) NOT NULL,
  `Transaction_Number` varchar(50) NOT NULL,
  `Customer_ID` int(11) DEFAULT NULL,
  `User_ID` int(11) DEFAULT NULL,
  `Subtotal` decimal(12,2) NOT NULL,
  `Amount_Paid` decimal(12,2) NOT NULL,
  `Change_Amount` decimal(10,2) GENERATED ALWAYS AS (`Amount_Paid` - `Total`) STORED,
  `is_Online` enum('Yes','No') NOT NULL DEFAULT 'No',
  `Payment_Method` enum('CASH','GCASH','BANK TRANSFER') NOT NULL,
  `Reference_Number` varchar(255) DEFAULT NULL,
  `Drawer_ID` int(11) DEFAULT NULL,
  `Sale_Date` timestamp NOT NULL DEFAULT current_timestamp(),
  `Status` varchar(50) DEFAULT NULL,
  `Discount` decimal(10,2) DEFAULT 0.00,
  `Discount_Type` enum('PERCENT','FIXED') DEFAULT 'FIXED',
  `Discount_Amount` decimal(10,2) DEFAULT 0.00,
  `Promo_Discount` decimal(10,2) DEFAULT 0.00,
  `Total` decimal(10,2) DEFAULT 0.00,
  `Rider_Name` varchar(255) DEFAULT NULL,
  `Rider_Contact` varchar(50) DEFAULT NULL,
  `Rider_Vehicle` varchar(100) DEFAULT NULL,
  `Est_Delivery_Time` datetime DEFAULT NULL,
  `Delivery_Notes` text DEFAULT NULL,
  `Order_Source` varchar(100) DEFAULT NULL,
  `Shipping_Fee` decimal(10,2) DEFAULT 0.00,
  `Points_Redeemed` int(11) DEFAULT 0,
  `Handled_By` int(11) DEFAULT NULL,
  `Handled_Date` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `sales_item`
--

CREATE TABLE `sales_item` (
  `Item_ID` int(11) NOT NULL,
  `Sale_ID` int(11) NOT NULL,
  `Variant_ID` int(11) NOT NULL,
  `Quantity` int(11) NOT NULL,
  `Price` decimal(10,2) NOT NULL,
  `Subtotal` decimal(12,2) GENERATED ALWAYS AS (`Quantity` * `Price`) STORED,
  `Status` enum('SOLD','EXCHANGED','RETURNED','VOIDED') DEFAULT 'SOLD',
  `Exchange_Date` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `settings`
--

CREATE TABLE `settings` (
  `id` int(11) NOT NULL,
  `store_name` varchar(255) DEFAULT 'KICKS ON THE SOUTH',
  `store_address` varchar(255) DEFAULT 'South City',
  `store_contact` varchar(50) DEFAULT '09XX-XXX-XXXX',
  `theme` varchar(20) DEFAULT 'light',
  `receipt_header` text DEFAULT NULL,
  `receipt_footer` text DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `settings`
--

INSERT INTO `settings` (`id`, `store_name`, `store_address`, `store_contact`, `theme`, `receipt_header`, `receipt_footer`) VALUES
(1, 'KICKS ON THE SOUTH', ' phase3 block16 lot34, southville 3, Poblacion, Muntinlupa, 1776 Metro Manila', '0929 976 4160', 'dark', 'Premium Sneakers & Streetwear', 'Thank you for shopping!\r\n-- For recording purposes only. --\r\n-- NO TAX CLAIMS. --');

-- --------------------------------------------------------

--
-- Table structure for table `sizes`
--

CREATE TABLE `sizes` (
  `Size_ID` int(11) NOT NULL,
  `Size` varchar(20) NOT NULL,
  `Size_Unit` enum('US','EU') NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `sizes`
--

INSERT INTO `sizes` (`Size_ID`, `Size`, `Size_Unit`) VALUES
(4, '10', 'US'),
(5, '11', 'US'),
(7, '36', 'US'),
(8, '37', 'US'),
(9, '40', 'US'),
(11, '6', 'US'),
(1, '7', 'US'),
(2, '8', 'US'),
(3, '9', 'US'),
(10, 'Assorted', 'US'),
(23, 'Black', 'US'),
(15, 'L', ''),
(21, 'M', 'US'),
(22, 'One Size', 'US'),
(13, 'S', ''),
(20, 'Small, 31L', 'US'),
(19, 'XL', ''),
(16, 'XLL', ''),
(12, 'XS', '');

-- --------------------------------------------------------

--
-- Table structure for table `stock_audit_details`
--

CREATE TABLE `stock_audit_details` (
  `audit_detail_id` int(11) NOT NULL,
  `audit_id` int(11) NOT NULL,
  `Inventory_ID` int(11) NOT NULL,
  `system_quantity` int(11) NOT NULL,
  `physical_quantity` int(11) NOT NULL,
  `discrepancy` int(11) DEFAULT NULL,
  `remarks` text DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `store_reviews`
--

CREATE TABLE `store_reviews` (
  `Review_ID` int(11) NOT NULL,
  `customer_name` varchar(100) NOT NULL,
  `rating` tinyint(4) NOT NULL DEFAULT 5,
  `comment` text NOT NULL,
  `image_url` varchar(255) DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `store_reviews`
--

INSERT INTO `store_reviews` (`Review_ID`, `customer_name`, `rating`, `comment`, `image_url`, `is_active`, `created_at`) VALUES
(1, 'Mika Santos', 5, 'Fast checkout and the sneakers arrived in perfect condition.', '', 1, '2026-08-24 16:10:31'),
(2, 'Jared Cruz', 5, 'The whole ordering experience felt premium from start to finish.', '', 1, '2026-08-24 16:10:31'),
(3, 'Liza Reyes', 5, 'Great quality and super easy to track my order.', '', 1, '2026-08-24 16:10:31');

-- --------------------------------------------------------

--
-- Table structure for table `supplier`
--

CREATE TABLE `supplier` (
  `Supplier_ID` int(11) NOT NULL,
  `Supplier_Name` varchar(50) NOT NULL,
  `Contact_Number` varchar(15) DEFAULT NULL,
  `Email` varchar(255) DEFAULT NULL,
  `Address` text DEFAULT NULL,
  `Is_Active` tinyint(1) NOT NULL DEFAULT 1,
  `Created_At` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `supplier`
--

INSERT INTO `supplier` (`Supplier_ID`, `Supplier_Name`, `Contact_Number`, `Email`, `Address`, `Is_Active`, `Created_At`) VALUES
(1, 'Shoe Factory', '0987654321', '10cineeeee@gmail.com', 'Las Pinas City', 1, '2026-02-09 14:43:48'),
(3, 'Biel\'s Factory', '09876543219', 'biel@gmail.com', 'Poblacion Muntinlupa city', 1, '2026-06-01 04:43:46'),
(4, 'Helen Ombuga', '09627347131', 'h@gmail.com', 'Blk 19 Lot 10 Saint Anthony Street, Maligaya Compound, Quezon City', 1, '2026-08-19 13:02:22'),
(5, 'Vito Ocampo', '09766781209', 'vito@gmail.com', 'Marikina City', 1, '2026-08-20 04:53:02');

-- --------------------------------------------------------

--
-- Table structure for table `system_audit_logs`
--

CREATE TABLE `system_audit_logs` (
  `Log_ID` int(11) NOT NULL,
  `User_ID` int(11) NOT NULL,
  `Action` varchar(100) NOT NULL,
  `Entity_ID` int(11) DEFAULT NULL,
  `Description` text DEFAULT NULL,
  `Log_Date` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `users`
--

CREATE TABLE `users` (
  `User_ID` int(11) NOT NULL,
  `Username` varchar(50) NOT NULL,
  `First_Name` varchar(100) NOT NULL,
  `Last_Name` varchar(100) NOT NULL,
  `Email` varchar(255) DEFAULT NULL,
  `Password_Hash` varchar(255) NOT NULL,
  `Role` enum('ADMIN','INVENTORY_STAFF','CASHIER','OWNER') NOT NULL,
  `Status` enum('ACTIVE','INACTIVE') DEFAULT 'ACTIVE',
  `Last_Login` datetime DEFAULT NULL,
  `Changed_Password` tinyint(1) DEFAULT 0,
  `Login_Attempts` tinyint(4) DEFAULT 3,
  `Created_At` timestamp NOT NULL DEFAULT current_timestamp(),
  `Reset_Code` varchar(10) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `users`
--

INSERT INTO `users` (`User_ID`, `Username`, `First_Name`, `Last_Name`, `Email`, `Password_Hash`, `Role`, `Status`, `Last_Login`, `Changed_Password`, `Login_Attempts`, `Created_At`, `Reset_Code`) VALUES
(1, 'admin', 'Miguel', 'Olinares', 'loa.bsitoutreach.s0014@gmail.com', '$2y$10$BFX/5wJT51FRNQhvbN5pEuzGjIM9NsQGHKiK3tYJDD.Yi.9yYchIy', 'ADMIN', 'ACTIVE', '2026-08-24 15:28:14', 0, 3, '2026-01-27 11:50:17', '0'),
(5, 'staff1', 'John', 'Doe', '10cineeeee@gmail.com', '$2y$10$AVlKenX3TpcB.MqLVPjCROKI.rgPuLb2TI/tbPMK7fJNZAAcZnI/6', 'INVENTORY_STAFF', 'ACTIVE', '2026-08-24 15:35:59', 0, 3, '2026-02-10 15:13:14', '0'),
(6, 'France', 'Francine', 'Obis', 'loa.bsitoutreach.s0015@gmail.com', '$2y$10$GoiErggN2PYVw1tmdycRDuKIlT9BymjWifmQyt1UdaTnlCO3jrDNO', 'INVENTORY_STAFF', 'ACTIVE', '2026-03-18 01:04:32', 0, 3, '2026-03-17 16:59:16', '0'),
(8, 'cashier', 'Liza', 'Soberano', 'xxx.nishimura@gmail.com', '$2y$10$ThCadxcPAiJEe.KIJbBfceZpmo.Bu11VGJdFUS3iv1DbkrlFgvDy6', 'CASHIER', 'ACTIVE', '2026-08-24 15:36:49', 0, 3, '2026-03-26 00:51:44', '739742');

-- --------------------------------------------------------

--
-- Table structure for table `variant_images`
--

CREATE TABLE `variant_images` (
  `Image_ID` int(11) NOT NULL,
  `Variant_ID` int(11) NOT NULL,
  `Image_Path` varchar(500) NOT NULL,
  `Sort_Order` int(11) DEFAULT 0,
  `Created_At` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `variant_images`
--

INSERT INTO `variant_images` (`Image_ID`, `Variant_ID`, `Image_Path`, `Sort_Order`, `Created_At`) VALUES
(3, 15, 'uploads/products/variants/variant_15_1784179785_7376.webp', 0, '2026-07-16 05:29:45'),
(4, 28, 'https://encrypted-tbn0.gstatic.com/images?q=tbn:ANd9GcRK9nl7kHi98nisIkMAW9JhsZQxQznPjjXVDLc9AveYZw&s', 0, '2026-08-20 06:49:29'),
(5, 30, 'https://sportscentral.ph/cdn/shop/files/AURORA_DH7709-068_PHSFH000-2000.webp?v=1773509434', 0, '2026-08-20 06:50:22');

--
-- Indexes for dumped tables
--

--
-- Indexes for table `activity`
--
ALTER TABLE `activity`
  ADD PRIMARY KEY (`Activity_ID`),
  ADD UNIQUE KEY `Transaction_Number` (`Activity_Number`),
  ADD KEY `Processed_By` (`Processed_By`),
  ADD KEY `Approved_By` (`Approved_By`),
  ADD KEY `Customer_ID` (`Customer_ID`),
  ADD KEY `Supplier_ID` (`Supplier_ID`);

--
-- Indexes for table `activity_details`
--
ALTER TABLE `activity_details`
  ADD PRIMARY KEY (`Detail_ID`),
  ADD KEY `Transaction_ID` (`Activity_ID`),
  ADD KEY `Variant_ID` (`Variant_ID`);

--
-- Indexes for table `audit_details`
--
ALTER TABLE `audit_details`
  ADD PRIMARY KEY (`Detail_ID`),
  ADD KEY `Audit_ID` (`Audit_ID`),
  ADD KEY `Variant_ID` (`Variant_ID`);

--
-- Indexes for table `cart_action_logs`
--
ALTER TABLE `cart_action_logs`
  ADD PRIMARY KEY (`log_id`);

--
-- Indexes for table `category`
--
ALTER TABLE `category`
  ADD PRIMARY KEY (`Category_ID`),
  ADD UNIQUE KEY `Category_Name` (`Category_Name`);

--
-- Indexes for table `colors`
--
ALTER TABLE `colors`
  ADD PRIMARY KEY (`Color_ID`),
  ADD UNIQUE KEY `Color_Name` (`Color_Name`);

--
-- Indexes for table `customer`
--
ALTER TABLE `customer`
  ADD PRIMARY KEY (`Customer_ID`),
  ADD UNIQUE KEY `Username` (`Username`),
  ADD UNIQUE KEY `Email` (`Email`);

--
-- Indexes for table `customer_addresses`
--
ALTER TABLE `customer_addresses`
  ADD PRIMARY KEY (`Address_ID`),
  ADD KEY `Customer_ID` (`Customer_ID`);

--
-- Indexes for table `customer_orders`
--
ALTER TABLE `customer_orders`
  ADD PRIMARY KEY (`Order_ID`),
  ADD KEY `Customer_ID` (`Customer_ID`);

--
-- Indexes for table `customer_order_items`
--
ALTER TABLE `customer_order_items`
  ADD PRIMARY KEY (`Item_ID`),
  ADD KEY `Order_ID` (`Order_ID`);

--
-- Indexes for table `daily_audits`
--
ALTER TABLE `daily_audits`
  ADD PRIMARY KEY (`Audit_ID`),
  ADD UNIQUE KEY `unique_audit` (`Audit_Date`,`Audit_Type`),
  ADD KEY `Initiated_By` (`Initiated_By`),
  ADD KEY `Approved_By` (`Approved_By`);

--
-- Indexes for table `inventory`
--
ALTER TABLE `inventory`
  ADD PRIMARY KEY (`Inventory_ID`),
  ADD UNIQUE KEY `Variant_ID` (`Variant_ID`);

--
-- Indexes for table `notifications`
--
ALTER TABLE `notifications`
  ADD PRIMARY KEY (`Notification_ID`);

--
-- Indexes for table `pos_cart_sessions`
--
ALTER TABLE `pos_cart_sessions`
  ADD PRIMARY KEY (`user_id`);

--
-- Indexes for table `products`
--
ALTER TABLE `products`
  ADD PRIMARY KEY (`Product_ID`),
  ADD UNIQUE KEY `Code_Name` (`Code_Name`),
  ADD KEY `Category_ID` (`Category_ID`);

--
-- Indexes for table `product_reviews`
--
ALTER TABLE `product_reviews`
  ADD PRIMARY KEY (`Review_ID`),
  ADD UNIQUE KEY `Item_ID` (`Item_ID`),
  ADD KEY `Sale_ID` (`Sale_ID`),
  ADD KEY `Variant_ID` (`Variant_ID`),
  ADD KEY `Product_ID` (`Product_ID`),
  ADD KEY `Customer_ID` (`Customer_ID`);

--
-- Indexes for table `product_variants`
--
ALTER TABLE `product_variants`
  ADD PRIMARY KEY (`Variant_ID`),
  ADD UNIQUE KEY `SKU` (`SKU`),
  ADD UNIQUE KEY `unique_variant` (`Product_ID`,`Size_ID`,`Color_ID`),
  ADD UNIQUE KEY `Barcode` (`Barcode`),
  ADD KEY `Size_ID` (`Size_ID`),
  ADD KEY `Color_ID` (`Color_ID`);

--
-- Indexes for table `promotions`
--
ALTER TABLE `promotions`
  ADD PRIMARY KEY (`Promo_ID`);

--
-- Indexes for table `promotion_products`
--
ALTER TABLE `promotion_products`
  ADD PRIMARY KEY (`Promo_ID`,`Product_ID`),
  ADD KEY `Product_ID` (`Product_ID`);

--
-- Indexes for table `purchase_orders`
--
ALTER TABLE `purchase_orders`
  ADD PRIMARY KEY (`Purchase_Order_ID`),
  ADD KEY `Supplier_ID` (`Supplier_ID`),
  ADD KEY `User_ID` (`User_ID`);

--
-- Indexes for table `rtv_records`
--
ALTER TABLE `rtv_records`
  ADD PRIMARY KEY (`rtv_id`),
  ADD KEY `Variant_ID` (`Variant_ID`),
  ADD KEY `Supplier_ID` (`Supplier_ID`),
  ADD KEY `fk_rtv_sales` (`Sale_ID`);

--
-- Indexes for table `sales`
--
ALTER TABLE `sales`
  ADD PRIMARY KEY (`Sale_ID`),
  ADD UNIQUE KEY `Sale_Number` (`Transaction_Number`),
  ADD KEY `Customer_ID` (`Customer_ID`),
  ADD KEY `User_ID` (`User_ID`);

--
-- Indexes for table `sales_item`
--
ALTER TABLE `sales_item`
  ADD PRIMARY KEY (`Item_ID`),
  ADD KEY `Sale_ID` (`Sale_ID`),
  ADD KEY `Variant_ID` (`Variant_ID`);

--
-- Indexes for table `settings`
--
ALTER TABLE `settings`
  ADD PRIMARY KEY (`id`);

--
-- Indexes for table `sizes`
--
ALTER TABLE `sizes`
  ADD PRIMARY KEY (`Size_ID`),
  ADD UNIQUE KEY `unique_size_unit` (`Size`,`Size_Unit`);

--
-- Indexes for table `stock_audit_details`
--
ALTER TABLE `stock_audit_details`
  ADD PRIMARY KEY (`audit_detail_id`);

--
-- Indexes for table `store_reviews`
--
ALTER TABLE `store_reviews`
  ADD PRIMARY KEY (`Review_ID`);

--
-- Indexes for table `supplier`
--
ALTER TABLE `supplier`
  ADD PRIMARY KEY (`Supplier_ID`);

--
-- Indexes for table `system_audit_logs`
--
ALTER TABLE `system_audit_logs`
  ADD PRIMARY KEY (`Log_ID`),
  ADD KEY `User_ID` (`User_ID`);

--
-- Indexes for table `users`
--
ALTER TABLE `users`
  ADD PRIMARY KEY (`User_ID`),
  ADD UNIQUE KEY `Username` (`Username`),
  ADD UNIQUE KEY `idx_user_email` (`Email`);

--
-- Indexes for table `variant_images`
--
ALTER TABLE `variant_images`
  ADD PRIMARY KEY (`Image_ID`),
  ADD KEY `Variant_ID` (`Variant_ID`);

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `activity`
--
ALTER TABLE `activity`
  MODIFY `Activity_ID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `activity_details`
--
ALTER TABLE `activity_details`
  MODIFY `Detail_ID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `audit_details`
--
ALTER TABLE `audit_details`
  MODIFY `Detail_ID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `cart_action_logs`
--
ALTER TABLE `cart_action_logs`
  MODIFY `log_id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `category`
--
ALTER TABLE `category`
  MODIFY `Category_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=7;

--
-- AUTO_INCREMENT for table `colors`
--
ALTER TABLE `colors`
  MODIFY `Color_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=20;

--
-- AUTO_INCREMENT for table `customer`
--
ALTER TABLE `customer`
  MODIFY `Customer_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=16;

--
-- AUTO_INCREMENT for table `customer_addresses`
--
ALTER TABLE `customer_addresses`
  MODIFY `Address_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=13;

--
-- AUTO_INCREMENT for table `customer_orders`
--
ALTER TABLE `customer_orders`
  MODIFY `Order_ID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `customer_order_items`
--
ALTER TABLE `customer_order_items`
  MODIFY `Item_ID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `daily_audits`
--
ALTER TABLE `daily_audits`
  MODIFY `Audit_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=51;

--
-- AUTO_INCREMENT for table `inventory`
--
ALTER TABLE `inventory`
  MODIFY `Inventory_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=47;

--
-- AUTO_INCREMENT for table `notifications`
--
ALTER TABLE `notifications`
  MODIFY `Notification_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=2;

--
-- AUTO_INCREMENT for table `products`
--
ALTER TABLE `products`
  MODIFY `Product_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=37;

--
-- AUTO_INCREMENT for table `product_reviews`
--
ALTER TABLE `product_reviews`
  MODIFY `Review_ID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `product_variants`
--
ALTER TABLE `product_variants`
  MODIFY `Variant_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=47;

--
-- AUTO_INCREMENT for table `promotions`
--
ALTER TABLE `promotions`
  MODIFY `Promo_ID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `purchase_orders`
--
ALTER TABLE `purchase_orders`
  MODIFY `Purchase_Order_ID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `rtv_records`
--
ALTER TABLE `rtv_records`
  MODIFY `rtv_id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `sales`
--
ALTER TABLE `sales`
  MODIFY `Sale_ID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `sales_item`
--
ALTER TABLE `sales_item`
  MODIFY `Item_ID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `settings`
--
ALTER TABLE `settings`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=2;

--
-- AUTO_INCREMENT for table `sizes`
--
ALTER TABLE `sizes`
  MODIFY `Size_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=24;

--
-- AUTO_INCREMENT for table `stock_audit_details`
--
ALTER TABLE `stock_audit_details`
  MODIFY `audit_detail_id` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `store_reviews`
--
ALTER TABLE `store_reviews`
  MODIFY `Review_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=4;

--
-- AUTO_INCREMENT for table `supplier`
--
ALTER TABLE `supplier`
  MODIFY `Supplier_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=6;

--
-- AUTO_INCREMENT for table `system_audit_logs`
--
ALTER TABLE `system_audit_logs`
  MODIFY `Log_ID` int(11) NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `users`
--
ALTER TABLE `users`
  MODIFY `User_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=9;

--
-- AUTO_INCREMENT for table `variant_images`
--
ALTER TABLE `variant_images`
  MODIFY `Image_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=6;

--
-- Constraints for dumped tables
--

--
-- Constraints for table `activity`
--
ALTER TABLE `activity`
  ADD CONSTRAINT `activity_ibfk_1` FOREIGN KEY (`Processed_By`) REFERENCES `users` (`User_ID`),
  ADD CONSTRAINT `activity_ibfk_2` FOREIGN KEY (`Approved_By`) REFERENCES `users` (`User_ID`),
  ADD CONSTRAINT `activity_ibfk_3` FOREIGN KEY (`Customer_ID`) REFERENCES `customer` (`Customer_ID`),
  ADD CONSTRAINT `activity_ibfk_4` FOREIGN KEY (`Supplier_ID`) REFERENCES `supplier` (`Supplier_ID`);

--
-- Constraints for table `audit_details`
--
ALTER TABLE `audit_details`
  ADD CONSTRAINT `audit_details_ibfk_1` FOREIGN KEY (`Audit_ID`) REFERENCES `daily_audits` (`Audit_ID`) ON DELETE CASCADE,
  ADD CONSTRAINT `audit_details_ibfk_2` FOREIGN KEY (`Variant_ID`) REFERENCES `product_variants` (`Variant_ID`);

--
-- Constraints for table `customer_addresses`
--
ALTER TABLE `customer_addresses`
  ADD CONSTRAINT `fk_customer_addresses_customer` FOREIGN KEY (`Customer_ID`) REFERENCES `customer` (`Customer_ID`) ON DELETE CASCADE;
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
