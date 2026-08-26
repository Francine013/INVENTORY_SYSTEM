import re

tables_to_restore = [
    '`sales`',
    '`sales_item`',
    '`customer_orders`',
    '`notifications`',
    '`activity`'
]

output_queries = ["SET FOREIGN_KEY_CHECKS = 0;\n"]
with open('inventory_db (4).sql', 'r', encoding='utf-8') as f:
    in_target_table = False
    
    for line in f:
        if line.startswith('INSERT INTO'):
            in_target_table = False
            for t in tables_to_restore:
                if line.startswith(f'INSERT INTO {t}'):
                    in_target_table = True
                    # Use INSERT IGNORE instead of REPLACE to completely avoid foreign key cascade issues
                    # since we just want to restore missing rows.
                    line = line.replace('INSERT INTO', 'INSERT IGNORE INTO')
                    break
        
        if in_target_table:
            output_queries.append(line)
            if line.strip().endswith(';'):
                in_target_table = False

output_queries.append("SET FOREIGN_KEY_CHECKS = 1;\n")

with open('restore_data.sql', 'w', encoding='utf-8') as out_f:
    out_f.writelines(output_queries)

print(f"Extracted {len(output_queries)} lines of INSERT data for targeted tables.")
