import sys

def fix_conflicts(filepath):
    with open(filepath, 'r', encoding='utf-8') as f:
        lines = f.readlines()
        
    new_lines = []
    state = 0  # 0: normal, 1: upstream, 2: stash
    
    for line in lines:
        if line.startswith("<<<<<<< "):
            state = 1
        elif line.startswith("======="):
            state = 2
        elif line.startswith(">>>>>>> "):
            state = 0
        else:
            if state == 0 or state == 2:
                new_lines.append(line)
                
    with open(filepath, 'w', encoding='utf-8') as f:
        f.writelines(new_lines)

if __name__ == '__main__':
    fix_conflicts('c:/xampp/htdocs/INVENTORY_SYSTEM/dashboard.php')
