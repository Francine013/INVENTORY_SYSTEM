DROP TABLE IF EXISTS tmp_txn_map;
CREATE TABLE tmp_txn_map AS
SELECT Sale_ID,
       Transaction_Number AS Old_Txn,
       CONCAT('TRANS-', DATE_FORMAT(Sale_Date, '%Y%m%d'), '-', LPAD(
           ROW_NUMBER() OVER(PARTITION BY DATE_FORMAT(Sale_Date, '%Y%m%d') ORDER BY Sale_ID ASC)
       , 4, '0')) AS New_Txn
FROM sales;

UPDATE customer_orders co
JOIN tmp_txn_map t ON co.Transaction_Number = t.Old_Txn
SET co.Transaction_Number = t.New_Txn;

UPDATE notifications n
JOIN tmp_txn_map t ON n.Message LIKE CONCAT('%', t.Old_Txn, '%')
SET n.Message = REPLACE(n.Message, t.Old_Txn, t.New_Txn);

UPDATE activity a
JOIN tmp_txn_map t ON a.Notes LIKE CONCAT('%', t.Old_Txn, '%')
SET a.Notes = REPLACE(a.Notes, t.Old_Txn, t.New_Txn);

SET FOREIGN_KEY_CHECKS = 0;
UPDATE sales s
JOIN tmp_txn_map t ON s.Sale_ID = t.Sale_ID
SET s.Transaction_Number = t.New_Txn;
SET FOREIGN_KEY_CHECKS = 1;

DROP TABLE tmp_txn_map;
