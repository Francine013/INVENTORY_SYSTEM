-- Add exchange columns to activity table
ALTER TABLE `activity`
  ADD COLUMN `Is_Exchange` TINYINT(1) DEFAULT 0 AFTER `Activity_Type`,
  ADD COLUMN `Exchange_Item_ID` INT(11) DEFAULT NULL AFTER `Is_Exchange`,
  ADD COLUMN `Exchange_Credit` DECIMAL(12,2) DEFAULT 0.00 AFTER `Exchange_Item_ID`,
  ADD COLUMN `Exchange_Difference` DECIMAL(12,2) DEFAULT 0.00 AFTER `Exchange_Credit`;

-- Index on Exchange_Item_ID for lookups
ALTER TABLE `activity` ADD INDEX (`Exchange_Item_ID`);

-- NOTE: This migration only adds columns; migrating existing sales exchange rows into activity should be performed
-- by running a separate PHP migration that inserts EXCHANGE activity rows and copies values from sales.
