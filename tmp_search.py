with open('reports.php', 'r', encoding='utf-8', errors='ignore') as f:
    for i, line in enumerate(f):
        if 'print' in line.lower() or 'render_full_table' in line.lower():
            print(f"{i+1}: {line.strip()[:100]}")
